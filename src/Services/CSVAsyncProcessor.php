<?php

declare(strict_types=1);

namespace Nvl\Csv\Services;

use Closure;
use DomainException;
use Illuminate\Bus\Batch;
use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Nvl\Csv\Enums\CSVDelimiterEnum;
use Nvl\Csv\Enums\CSVDuplicateStrategyEnum;
use Nvl\Csv\Enums\CSVEncodingEnum;
use Nvl\Csv\Enums\CSVErrorLevelEnum;
use Nvl\Csv\Enums\CSVTypeEnum;
use Nvl\Csv\Exceptions\CSVDispatchException;
use Nvl\Csv\Exceptions\CSVValidationException;
use Nvl\Csv\Jobs\ProcessCSVChunkJob;
use Nvl\Csv\Ownership\CSVBatchCallbacks;
use Nvl\Csv\ValueObjects\CSVFieldMapping;
use Nvl\Csv\ValueObjects\CSVWorkReference;
use Nvl\Support\Config\PackageOptions;
use Nvl\Support\Ownership\Contracts\OwnershipQueueContext;
use Nvl\Support\Ownership\Enums\OwnershipContextMode;
use Nvl\Support\Ownership\Exceptions\OwnershipViolation;
use Nvl\Support\Ownership\Services\OwnershipContextResolver;
use Nvl\Support\Ownership\ValueObjects\OwnershipJobEnvelope;
use Throwable;

/**
 * Stages bounded private CSV chunks for a registered, durable row handler.
 *
 * @api
 */
final class CSVAsyncProcessor
{
    /** Encoded byte budget of one staged chunk file. */
    private const int ChunkBytes = 8388608;

    private ?string $filePath = null;

    /** @var array<string,mixed> */
    private array $options = [];

    private int $chunkSize = 1000;

    private ?string $handlerAlias = null;

    private int $handlerVersion = 1;

    /** @var array<string,CSVFieldMapping> */
    private array $fieldMappings = [];

    public function __construct(
        private readonly CSVWorkStore $workStore,
        private readonly BatchRepository $batches,
        private readonly CSVHandlerRegistry $handlers,
        private readonly OwnershipContextResolver $ownership,
        private readonly OwnershipQueueContext $ownershipQueue,
    ) {}

    public static function make(): self
    {
        return Container::getInstance()->make(self::class);
    }

    public function fromFile(string $path): self
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException('CSV source must be a readable file.');
        }
        $this->filePath = $path;

        return $this;
    }

    /** @param array<string,mixed> $options */
    public function withOptions(array $options): self
    {
        $options = $this->normalizeOptions($options);
        $this->assertJsonOptions($options);
        (new CsvImporter)->withOptions($options);
        $this->options = $options;

        return $this;
    }

    public function withChunkSize(int $size): self
    {
        if ($size < 1 || $size > 100000) {
            throw new InvalidArgumentException('CSV chunk size must be between 1 and 100000.');
        }
        $this->chunkSize = $size;

        return $this;
    }

    public function usingHandler(string $alias, int $version = 1): self
    {
        if (! $this->handlers->has($alias, $version)) {
            throw new InvalidArgumentException("CSV handler [{$alias}] is not registered.");
        }
        $this->handlerAlias = $alias;
        $this->handlerVersion = $version;

        return $this;
    }

    public function mapField(string $source, string $target, ?CSVFieldMapping $mapping = null): self
    {
        $mapping ??= CSVFieldMapping::simple($source, $target);
        if ($mapping->transformer !== null || $mapping->validators !== []) {
            throw new OwnershipViolation('Queued CSV mappings cannot capture callbacks.');
        }
        $this->fieldMappings[$source] = $mapping;

        return $this;
    }

    /** Closures are synchronous only; queued work must use an allowlisted class handler. */
    public function processRow(Closure $processor): never
    {
        throw new OwnershipViolation('Queued CSV work requires a registered row handler.');
    }

    public function onProgress(Closure $callback): never
    {
        throw new OwnershipViolation('Queued CSV callbacks require a registered durable handler.');
    }

    public function onBatchComplete(Closure $callback): never
    {
        throw new OwnershipViolation('Queued CSV callbacks require a registered durable handler.');
    }

    public function onComplete(Closure $callback): never
    {
        throw new OwnershipViolation('Queued CSV callbacks require a registered durable handler.');
    }

    public function processAsync(): Batch
    {
        if ($this->filePath === null || $this->handlerAlias === null || ! $this->handlers->has($this->handlerAlias, $this->handlerVersion)) {
            throw new InvalidArgumentException('CSV source and registered handler are required before enqueueing.');
        }
        $source = $this->options['connection'] ?? null;
        if ($source !== null && ! is_string($source)) {
            throw new InvalidArgumentException('CSV source connection must be a configured connection name.');
        }
        $queueConnectionName = PackageOptions::queueConnection('csv');
        $queueDbConnection = config("queue.connections.{$queueConnectionName}.driver") === 'database'
            ? config("queue.connections.{$queueConnectionName}.connection")
            : false;
        if (DB::connection($source)->transactionLevel() !== 0
            || ($this->batches instanceof DatabaseBatchRepository && $this->batches->getConnection()->transactionLevel() !== 0)
            || ($queueDbConnection !== false && (is_string($queueDbConnection) || $queueDbConnection === null) && DB::connection($queueDbConnection)->transactionLevel() !== 0)) {
            throw new DomainException('Queued CSV production must start outside existing source and batch database transactions.');
        }
        $snapshot = $this->ownership->current()->snapshot();
        $envelope = $snapshot->mode === OwnershipContextMode::Unresolved
            ? $this->ownershipQueue->captureUnowned()
            : OwnershipJobEnvelope::fromSnapshot($snapshot);

        return $this->ownershipQueue->run($envelope, function () use ($envelope): Batch {
            $disk = config('nvl-csv.work.disk', 'local');
            if (! is_string($disk) || $disk === '') {
                throw new OwnershipViolation('CSV work requires a configured private disk.');
            }
            $work = CSVWorkReference::forOwnership((string) Str::uuid(), $envelope, $disk, $this->handlerAlias ?? throw new OwnershipViolation, $this->handlerVersion);
            $jobs = $this->stage($work, $envelope);
            foreach ($jobs as $job) {
                $job->afterCommit();
            }
            try {
                $batch = $this->ownershipQueue->captureBatch(
                    Bus::batch($jobs)->name('CSV Processing: '.$work->workId)->allowFailures()
                        ->withOption('nvl_csv', ['work_id' => $work->workId])
                        ->finally(CSVBatchCallbacks::cleanup($work))
                        ->onConnection(PackageOptions::queueConnection('csv'))
                        ->onQueue(PackageOptions::queueName('csv')),
                );
            } catch (Throwable $error) {
                $this->workStore->delete($work);
                throw $error;
            }

            // Once dispatch begins, a handler may already have run (for example on the sync queue).
            CSVBatchCallbacks::beginDispatch($work);
            try {
                $dispatched = $batch->dispatch();
            } catch (Throwable $error) {
                CSVBatchCallbacks::endDispatch($work);
                throw CSVDispatchException::afterDeliveryBegan($work, $error);
            }
            if (CSVBatchCallbacks::endDispatch($work)) {
                // Every row is applied; a cleanup failure must not invite a retry that applies them again.
                try {
                    $this->workStore->delete($work);
                } catch (Throwable $error) {
                    report($error);
                }
            }

            return $dispatched;
        });
    }

    /**
     * Read the selected Laravel batch's status and job counts.
     *
     * @return array{status:'not_found'}|array{
     *     id:string, status:'processing'|'cancelled'|'completed'|'completed_with_failures',
     *     processed_jobs:int, pending_jobs:int, failed_jobs:int, total_jobs:int
     * }
     */
    public function getBatchStatus(string $batchId): array
    {
        $batch = $this->findCsvBatch($batchId);
        if ($batch === null) {
            return ['status' => 'not_found'];
        }

        return ['id' => $batch->id, 'status' => $batch->cancelled() ? 'cancelled' : ($batch->finished() ? ($batch->hasFailures() ? 'completed_with_failures' : 'completed') : 'processing'),
            'processed_jobs' => $batch->processedJobs(), 'pending_jobs' => $batch->pendingJobs,
            'failed_jobs' => $batch->failedJobs, 'total_jobs' => $batch->totalJobs];
    }

    public function cancelBatch(string $batchId): bool
    {
        $batch = $this->findCsvBatch($batchId);
        if ($batch === null) {
            return false;
        }
        $batch->cancel();

        return true;
    }

    /** Resolve only batches staged by this package, never arbitrary Laravel Bus batches. */
    private function findCsvBatch(string $batchId): ?Batch
    {
        if ($batchId === '') {
            return null;
        }

        $batch = Bus::findBatch($batchId);
        if ($batch === null) {
            return null;
        }

        $marker = $batch->options['nvl_csv'] ?? null;
        if (! is_array($marker)
            || ! is_string($marker['work_id'] ?? null)
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $marker['work_id']) !== 1
            || $batch->name !== 'CSV Processing: '.$marker['work_id']) {
            return null;
        }

        return $batch;
    }

    /** @return list<ProcessCSVChunkJob> */
    private function stage(CSVWorkReference $work, OwnershipJobEnvelope $envelope): array
    {
        $options = $this->options;
        $mappings = array_map(static fn (CSVFieldMapping $mapping): array => $mapping->toArray(), $this->fieldMappings);
        json_encode(['options' => $options, 'mappings' => $mappings], JSON_THROW_ON_ERROR);
        $importer = (new CsvImporter)->withOptions($options)->fromFile($this->filePath ?? throw new OwnershipViolation)
            ->mapFields($this->fieldMappings)
            ->stopOnError()->withErrorThreshold(CSVErrorLevelEnum::WARNING);
        $chunks = [];
        $buffer = [];
        $bufferBytes = 2;
        $index = 0;
        try {
            // Rows are staged after the full mapping pipeline: canonical, typed, unique and required-checked.
            foreach ($importer->stream() as $rowNumber => $row) {
                $encoded = json_encode(['row_number' => $rowNumber, 'data' => $row], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
                if (strlen($encoded) + 2 > self::ChunkBytes) {
                    throw new OwnershipViolation('CSV row exceeds the private storage bound and cannot be staged.');
                }
                if ($buffer !== [] && $bufferBytes + 1 + strlen($encoded) > self::ChunkBytes) {
                    $chunks[] = $this->writeChunk($work, $index++, $buffer);
                    $buffer = [];
                    $bufferBytes = 2;
                }
                $bufferBytes += ($buffer === [] ? 0 : 1) + strlen($encoded);
                $buffer[] = $encoded;
                if (count($buffer) >= $this->chunkSize) {
                    $chunks[] = $this->writeChunk($work, $index++, $buffer);
                    $buffer = [];
                    $bufferBytes = 2;
                }
            }
            if ($buffer !== []) {
                $chunks[] = $this->writeChunk($work, $index, $buffer);
            }
            if ($chunks === []) {
                throw new CSVValidationException('CSV source contains no data rows to queue.');
            }
            $checksum = $this->workStore->write($work, ['options' => $options, 'mappings' => $mappings, 'chunks' => $chunks]);
        } catch (Throwable $error) {
            Storage::disk($work->disk)->deleteDirectory(dirname($work->manifestPath));
            throw $error;
        }

        return array_map(static fn (array $chunk): ProcessCSVChunkJob => ProcessCSVChunkJob::fromOwnershipWork($work, $chunk['index'], $envelope, $checksum), $chunks);
    }

    /** @param list<string> $rows JSON-encoded staged rows
     * @return array{index:int,path:string,sha256:string,rows:int}
     */
    private function writeChunk(CSVWorkReference $work, int $index, array $rows): array
    {
        $path = dirname($work->manifestPath).'/chunks/'.$index.'.json';
        $payload = '['.implode(',', $rows).']';
        if (strlen($payload) > self::ChunkBytes || ! Storage::disk($work->disk)->put($path, $payload, ['visibility' => 'private'])) {
            throw new OwnershipViolation('CSV chunk exceeds the private storage bound or cannot be staged.');
        }

        return ['index' => $index, 'path' => $path, 'sha256' => hash('sha256', $payload), 'rows' => count($rows)];
    }

    private function assertJsonOptions(mixed $value, int $depth = 0): void
    {
        if ($depth > 32 || (! is_null($value) && ! is_scalar($value) && ! is_array($value))) {
            throw new OwnershipViolation('Queued CSV options accept bounded JSON values only.');
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->assertJsonOptions($item, $depth + 1);
            }
        }
    }

    /** @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function normalizeOptions(array $options): array
    {
        if (($options['delimiter'] ?? null) instanceof CSVDelimiterEnum) {
            $options['delimiter'] = $options['delimiter']->getCharacter();
        }
        foreach (['encoding' => CSVEncodingEnum::class, 'duplicate_strategy' => CSVDuplicateStrategyEnum::class] as $key => $enumClass) {
            if (($options[$key] ?? null) instanceof $enumClass) {
                $options[$key] = $options[$key]->value;
            }
        }
        if (is_array($options['column_types'] ?? null)) {
            foreach ($options['column_types'] as $field => $type) {
                if ($type instanceof CSVTypeEnum) {
                    $options['column_types'][$field] = $type->value;
                }
            }
        }

        return $options;
    }
}

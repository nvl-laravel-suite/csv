<?php

declare(strict_types=1);

use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\PendingBatch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Nvl\Csv\Enums\CSVDelimiterEnum;
use Nvl\Csv\Enums\CSVDuplicateStrategyEnum;
use Nvl\Csv\Enums\CSVEncodingEnum;
use Nvl\Csv\Enums\CSVTypeEnum;
use Nvl\Csv\Exceptions\CSVConfigurationException;
use Nvl\Csv\Exceptions\CSVValidationException;
use Nvl\Csv\Jobs\ProcessCSVChunkJob;
use Nvl\Csv\Services\CSVAsyncProcessor;
use Nvl\Csv\Services\CSVHandlerRegistry;
use Nvl\Csv\Services\CSVWorkStore;
use Nvl\Csv\Tests\Fixtures\OwnershipRowHandler;
use Nvl\Csv\ValueObjects\CSVFieldMapping;
use Nvl\Support\Ownership\Exceptions\OwnershipViolation;

beforeEach(function (): void {
    Storage::fake('local');
    app(CSVHandlerRegistry::class)->register('rows', OwnershipRowHandler::class);
});

it('rejects callback-bearing mappings before they enter a queued payload', function (): void {
    $mapping = CSVFieldMapping::withTransformer('name', 'display_name', fn (mixed $value): string => strtoupper((string) $value));
    expect(fn () => serialize($mapping))->toThrow(InvalidArgumentException::class, 'cannot be serialized')
        ->and(fn () => app(CSVAsyncProcessor::class)->mapField('name', 'display_name', $mapping))
        ->toThrow(OwnershipViolation::class);
});

it('rejects unregistered handlers and arbitrary queued callbacks before staging', function (): void {
    $path = $this->temporaryCsv("name\nJane\n");
    expect(fn () => app(CSVAsyncProcessor::class)->usingHandler('missing'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(CSVAsyncProcessor::class)->processRow(static function (): void {}))
        ->toThrow(OwnershipViolation::class)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('rejects non JSON queued options at configuration', function (): void {
    expect(fn () => app(CSVAsyncProcessor::class)->withOptions([
        'metadata' => ['callback' => static fn (): null => null],
    ]))->toThrow(OwnershipViolation::class)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('rejects unknown queued enum values before staging', function (): void {
    expect(fn () => app(CSVAsyncProcessor::class)->withOptions(['encoding' => 'not-an-encoding']))
        ->toThrow(CSVConfigurationException::class)
        ->and(fn () => app(CSVAsyncProcessor::class)->withOptions(['duplicate_strategy' => 'not-a-policy']))
        ->toThrow(CSVConfigurationException::class)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('stages a nondefault encoded source with canonical JSON enum option values', function (): void {
    Bus::fake();
    $path = $this->temporaryCsv(mb_convert_encoding("name;city\nAndré;Sofia\n", 'Windows-1252', 'UTF-8'));

    app(CSVAsyncProcessor::class)->fromFile($path)->withOptions([
        'encoding' => CSVEncodingEnum::WINDOWS_1252,
        'delimiter' => CSVDelimiterEnum::SEMICOLON,
        'duplicate_strategy' => CSVDuplicateStrategyEnum::SKIP,
    ])->usingHandler('rows')->processAsync();

    $manifestPath = collect(Storage::disk('local')->allFiles('ownership'))->first(static fn (string $file): bool => str_ends_with($file, '/manifest.json'));
    $manifest = Storage::disk('local')->json($manifestPath);
    $chunk = Storage::disk('local')->json($manifest['manifest']['chunks'][0]['path']);

    expect($manifest['manifest']['options']['encoding'])->toBe('Windows-1252')
        ->and($manifest['manifest']['options']['delimiter'])->toBe(';')
        ->and($manifest['manifest']['options']['duplicate_strategy'])->toBe('skip')
        ->and($chunk[0]['data']['name'])->toBe('André');
});

it('rejects unsupported duplicate strategies and unused options in queued imports before staging', function (): void {
    expect(fn () => app(CSVAsyncProcessor::class)->withOptions(['duplicate_strategy' => CSVDuplicateStrategyEnum::UPDATE]))
        ->toThrow(CSVConfigurationException::class, 'not supported')
        ->and(fn () => app(CSVAsyncProcessor::class)->withOptions(['duplicate_strategy' => 'merge']))
        ->toThrow(CSVConfigurationException::class, 'not supported')
        ->and(fn () => app(CSVAsyncProcessor::class)->withOptions(['processing_mode' => 'stream']))
        ->toThrow(CSVConfigurationException::class, 'Unknown CSV import option.')
        ->and(fn () => app(CSVAsyncProcessor::class)->withOptions(['chunk_size' => 100]))
        ->toThrow(CSVConfigurationException::class, 'Unknown CSV import option.')
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('fails queued staging for the error duplicate policy without dispatching or retaining work', function (): void {
    Bus::fake();
    $path = $this->temporaryCsv("name\nAda\nAda\n");

    expect(fn () => app(CSVAsyncProcessor::class)->fromFile($path)->withOptions([
        'unique_fields' => ['name'],
        'duplicate_strategy' => CSVDuplicateStrategyEnum::ERROR,
    ])->usingHandler('rows')->processAsync())->toThrow(CSVValidationException::class, 'Duplicate value');
    expect(Storage::disk('local')->allFiles())->toBe([]);
    Bus::assertNothingDispatched();
});

it('applies a scalar duplicate skip policy to queued chunk data', function (): void {
    Bus::fake();
    $path = $this->temporaryCsv("name\nAda\nAda\n");

    app(CSVAsyncProcessor::class)->fromFile($path)->withOptions([
        'unique_fields' => ['name'],
        'duplicate_strategy' => 'skip',
    ])->usingHandler('rows')->processAsync();

    $manifestPath = collect(Storage::disk('local')->allFiles('ownership'))->first(static fn (string $file): bool => str_ends_with($file, '/manifest.json'));
    $manifest = Storage::disk('local')->json($manifestPath);
    $chunk = Storage::disk('local')->json($manifest['manifest']['chunks'][0]['path']);

    expect($manifest['manifest']['options']['duplicate_strategy'])->toBe('skip')
        ->and($chunk)->toHaveCount(1);
});

it('stages bounded chunks instead of embedding source rows in jobs', function (): void {
    Bus::fake();
    $path = $this->temporaryCsv("id,name\n1,A\n2,B\n3,C\n");
    $batch = app(CSVAsyncProcessor::class)->fromFile($path)->withChunkSize(2)->usingHandler('rows')->processAsync();

    expect($batch->totalJobs)->toBe(2)
        ->and(Storage::disk('local')->allFiles('ownership'))->toHaveCount(3);
    Bus::assertBatched(function (PendingBatch $pending): bool {
        expect($pending->jobs)->toHaveCount(2);
        foreach ($pending->jobs as $job) {
            expect($job)->toBeInstanceOf(ProcessCSVChunkJob::class)
                ->and(serialize($job))->not->toContain('Jane')->not->toContain('SerializableClosure');
        }

        return true;
    });
});

it('tracks and cancels fake batches through the public API', function (): void {
    Bus::fake();
    $path = $this->temporaryCsv("id\n1\n");
    $processor = app(CSVAsyncProcessor::class)->fromFile($path)->usingHandler('rows');
    expect($processor->getBatchStatus('missing'))->toBe(['status' => 'not_found'])
        ->and($processor->cancelBatch('missing'))->toBeFalse();
    $batch = $processor->processAsync();
    expect($processor->getBatchStatus($batch->id)['total_jobs'])->toBe(1)
        ->and($processor->cancelBatch($batch->id))->toBeTrue()
        ->and($processor->getBatchStatus($batch->id)['status'])->toBe('cancelled');
});

it('validates asynchronous configuration before dispatch', function (): void {
    expect(fn () => app(CSVAsyncProcessor::class)->withChunkSize(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(CSVAsyncProcessor::class)->processAsync())->toThrow(InvalidArgumentException::class, 'source and registered handler');
});

it('enforces fluent mapping uniqueness across queued chunks', function (): void {
    Bus::fake();
    $path = $this->temporaryCsv("Email,Name\nada@example.test,Ada\nbob@example.test,Bob\nada@example.test,Ada Again\n");
    $queue = fn (string $strategy, ?CSVFieldMapping $required = null): CSVAsyncProcessor => tap(
        app(CSVAsyncProcessor::class)->fromFile($path)->withChunkSize(1)
            ->withOptions(['duplicate_strategy' => $strategy])
            ->mapField('Email', 'email', new CSVFieldMapping('Email', 'email', CSVTypeEnum::EMAIL, required: true, unique: true))
            ->mapField('Name', 'name')
            ->usingHandler('rows'),
        static fn (CSVAsyncProcessor $processor) => $required === null ? null : $processor->mapField($required->sourceField, $required->targetField, $required),
    );

    expect(fn () => $queue('error')->processAsync())->toThrow(CSVValidationException::class, 'Duplicate value')
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(fn () => $queue('skip', new CSVFieldMapping('Phone', 'phone', required: true))->processAsync())
        ->toThrow(CSVValidationException::class)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
    Bus::assertNothingDispatched();

    $queue('skip')->processAsync();
    $manifestPath = collect(Storage::disk('local')->allFiles('ownership'))->first(static fn (string $file): bool => str_ends_with($file, '/manifest.json'));
    $manifest = Storage::disk('local')->json($manifestPath);
    $rows = collect($manifest['manifest']['chunks'])->flatMap(static fn (array $chunk): array => Storage::disk('local')->json($chunk['path']))->all();

    expect($manifest['version'])->toBe(3)
        ->and($rows)->toBe([
            ['row_number' => 1, 'data' => ['email' => 'ada@example.test', 'name' => 'Ada']],
            ['row_number' => 2, 'data' => ['email' => 'bob@example.test', 'name' => 'Bob']],
        ]);
});

it('splits queued chunks by encoded byte budget', function (): void {
    Bus::fake();
    $payload = str_repeat('é', 3 * 512 * 1024);
    $path = $this->temporaryCsv("id,payload\n1,{$payload}\n2,{$payload}\n3,{$payload}\n");

    $batch = app(CSVAsyncProcessor::class)->fromFile($path)->usingHandler('rows')->processAsync();
    $manifestPath = collect(Storage::disk('local')->allFiles('ownership'))->first(static fn (string $file): bool => str_ends_with($file, '/manifest.json'));
    $chunks = Storage::disk('local')->json($manifestPath)['manifest']['chunks'];

    expect($batch->totalJobs)->toBe(2)
        ->and(array_column($chunks, 'rows'))->toBe([2, 1]);
    foreach ($chunks as $chunk) {
        $raw = Storage::disk('local')->get($chunk['path']);
        expect(strlen($raw))->toBeLessThanOrEqual(8388608)
            ->and(hash('sha256', $raw))->toBe($chunk['sha256'])
            ->and(json_decode($raw, true)[0]['data']['payload'])->toBe($payload);
    }
});

it('reports queued mapping failures with their source row and field', function (): void {
    Bus::fake();
    $path = $this->temporaryCsv("age\n42\nnot-an-integer\n");

    try {
        app(CSVAsyncProcessor::class)->fromFile($path)->usingHandler('rows')
            ->mapField('age', 'years', CSVFieldMapping::typed('age', 'years', CSVTypeEnum::INTEGER))->processAsync();
        $this->fail('Expected the queued mapping failure to surface from processAsync().');
    } catch (CSVValidationException $exception) {
        expect($exception->getMessage())->toBe("Field 'age' must be of type integer")
            ->and($exception->getAffectedRows())->toBe([2])
            ->and($exception->getRowErrors(2))->toBe(['age' => ["Field 'age' must be of type integer"]]);
    }

    expect(Storage::disk('local')->allFiles())->toBe([]);
    Bus::assertNothingDispatched();
});

it('refuses to inspect or cancel non-CSV batches', function (): void {
    Bus::fake();
    $otherBatch = Bus::batch([])->name('Billing Export')->dispatch();
    $spoofedNameBatch = Bus::batch([])->name('CSV Processing: 11111111-1111-4111-8111-111111111111')->dispatch();
    $processor = app(CSVAsyncProcessor::class);

    expect($processor->getBatchStatus($otherBatch->id))->toBe(['status' => 'not_found'])
        ->and($processor->cancelBatch($otherBatch->id))->toBeFalse()
        ->and(Bus::findBatch($otherBatch->id)?->cancelled())->toBeFalse()
        ->and($processor->getBatchStatus($spoofedNameBatch->id))->toBe(['status' => 'not_found'])
        ->and($processor->cancelBatch($spoofedNameBatch->id))->toBeFalse()
        ->and(Bus::findBatch($spoofedNameBatch->id)?->cancelled())->toBeFalse();
});

it('checks batch cancellation once per chunk instead of querying job_batches per row', function (): void {
    Schema::dropIfExists('jobs');
    Schema::dropIfExists('job_batches');
    Schema::dropIfExists('ownership_queue_probes');
    Schema::create('jobs', function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    Schema::create('job_batches', function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('name');
        $table->integer('total_jobs');
        $table->integer('pending_jobs');
        $table->integer('failed_jobs');
        $table->longText('failed_job_ids');
        $table->mediumText('options')->nullable();
        $table->integer('cancelled_at')->nullable();
        $table->integer('created_at');
        $table->integer('finished_at')->nullable();
    });
    Schema::create('ownership_queue_probes', function (Blueprint $table): void {
        $table->id();
        $table->string('stage');
        $table->string('owner');
        $table->string('label');
    });

    config()->set('queue.default', 'database');
    config()->set('queue.batching.database', config('database.default'));
    config()->set('queue.batching.table', 'job_batches');
    config()->set('nvl-csv.queue.connection', 'database');
    config()->set('nvl-csv.locks.store', 'array');

    $rows = ["name\n"];
    for ($i = 1; $i <= 25; $i++) {
        $rows[] = "Row {$i}\n";
    }
    $path = $this->temporaryCsv(implode('', $rows));

    try {
        $batch = app(CSVAsyncProcessor::class)
            ->fromFile($path)
            ->withChunkSize(25)
            ->usingHandler('rows')
            ->processAsync();

        // Also confirm real database non-CSV batches are ignored by getBatchStatus/cancelBatch.
        $nonCsvBatch = Bus::batch([])->name('Other Domain Batch')->dispatch();
        expect(app(CSVAsyncProcessor::class)->getBatchStatus($nonCsvBatch->id))->toBe(['status' => 'not_found'])
            ->and(app(CSVAsyncProcessor::class)->cancelBatch($nonCsvBatch->id))->toBeFalse()
            ->and(app(BatchRepository::class)->find($nonCsvBatch->id)?->cancelled())->toBeFalse()
            ->and(app(CSVAsyncProcessor::class)->getBatchStatus($batch->id)['total_jobs'])->toBe(1);

        $payload = json_decode(DB::table('jobs')->sole()->payload, true, flags: JSON_THROW_ON_ERROR);
        $job = unserialize($payload['data']['command']);
        expect($job)->toBeInstanceOf(ProcessCSVChunkJob::class);

        $batchQueries = 0;
        DB::listen(static function ($query) use (&$batchQueries): void {
            if (str_contains($query->sql, 'job_batches')) {
                $batchQueries++;
            }
        });

        $job->handle(app(CSVWorkStore::class), app(CSVHandlerRegistry::class));

        expect(DB::table('ownership_queue_probes')->where('stage', 'csv-row')->count())->toBe(25)
            ->and($batchQueries)->toBe(1);
    } finally {
        Schema::dropIfExists('jobs');
        Schema::dropIfExists('job_batches');
        Schema::dropIfExists('ownership_queue_probes');
    }
});

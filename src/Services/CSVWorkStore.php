<?php

declare(strict_types=1);

namespace Nvl\Csv\Services;

use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use JsonException;
use Nvl\Csv\ValueObjects\CSVWorkReference;
use RuntimeException;

/**
 * Persists and verifies private JSON manifests by canonical path and content identity.
 *
 * @internal
 */
final readonly class CSVWorkStore
{
    /** Version 3 stages canonical mapped rows; workers no longer apply field mappings. */
    public const int FormatVersion = 3;

    /** @param array<string,mixed> $manifest */
    public function write(CSVWorkReference $work, array $manifest): string
    {
        $this->assertReference($work);
        $this->assertJson($manifest);
        $payload = $this->identity($work, $manifest);
        $payload['checksum'] = $this->checksum($payload);
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        if (strlen($encoded) > 8388608 || ! Storage::disk($work->disk)->put($work->manifestPath, $encoded, ['visibility' => 'private'])) {
            throw new RuntimeException('Unable to persist the bounded private CSV manifest.');
        }

        return hash('sha256', $encoded);
    }

    /** @return array<string,mixed> */
    public function read(CSVWorkReference $work, ?string $expectedChecksum = null): array
    {
        $this->assertReference($work);
        $raw = Storage::disk($work->disk)->get($work->manifestPath);
        if (! is_string($raw) || strlen($raw) > 8388608) {
            throw new RuntimeException('CSV manifest is missing or exceeds its bounded representation.');
        }
        if ($expectedChecksum !== null && ! hash_equals($expectedChecksum, hash('sha256', $raw))) {
            throw new RuntimeException('The staged CSV manifest changed after staging.');
        }
        try {
            $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('CSV manifest is not valid JSON.');
        }
        if (! is_array($payload) || count($payload) !== 6 || ! is_array($payload['manifest'] ?? null) || ! is_string($payload['checksum'] ?? null)) {
            throw new RuntimeException('CSV manifest has an unsupported shape.');
        }
        $manifest = [];
        foreach ($payload['manifest'] as $key => $value) {
            if (! is_string($key)) {
                throw new RuntimeException('CSV manifests require named fields.');
            }
            $manifest[$key] = $value;
        }
        $identity = $this->identity($work, $manifest);
        if (! hash_equals($this->checksum($identity), $payload['checksum']) || [...$identity, 'checksum' => $payload['checksum']] !== $payload) {
            throw new RuntimeException('CSV manifest identity or checksum differs from the staged work.');
        }

        return $manifest;
    }

    /** Delete a canonical work directory after validating its manifest. */
    public function delete(CSVWorkReference $work): void
    {
        $this->read($work);
        Storage::disk($work->disk)->deleteDirectory(dirname($work->manifestPath));
    }

    /** Validate the work reference against canonical path and configured private storage. */
    private function assertReference(CSVWorkReference $work): void
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $work->workId) !== 1
            || $work->manifestPath !== CSVWorkReference::manifestPath($work->workId)
            || $work->disk !== config('nvl-csv.work.disk', 'local')
            || $work->handlerAlias === ''
            || strlen($work->handlerAlias) > 191
            || $work->handlerVersion < 1) {
            throw new InvalidArgumentException('CSV work reference is invalid for configured private storage.');
        }
    }

    /**
     * @param  array<string,mixed>  $manifest
     * @return array{version:int,work_id:string,handler_alias:string,handler_version:int,manifest:array<string,mixed>}
     */
    private function identity(CSVWorkReference $work, array $manifest): array
    {
        return [
            'version' => self::FormatVersion,
            'work_id' => $work->workId,
            'handler_alias' => $work->handlerAlias,
            'handler_version' => $work->handlerVersion,
            'manifest' => $manifest,
        ];
    }

    /** @param array<string,mixed> $payload */
    private function checksum(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Refuse serialized objects and excessive JSON nesting before writing. */
    private function assertJson(mixed $value, int $depth = 0): void
    {
        if ($depth > 32 || (! is_null($value) && ! is_scalar($value) && ! is_array($value))) {
            throw new InvalidArgumentException('CSV manifests accept bounded JSON values only.');
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->assertJson($item, $depth + 1);
            }
        }
    }
}

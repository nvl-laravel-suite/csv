<?php

declare(strict_types=1);

namespace Nvl\Csv\ValueObjects;

/** Scalar-only identity for one staged CSV work manifest. */
final readonly class CSVWorkReference
{
    public function __construct(
        public string $workId,
        public string $disk,
        public string $manifestPath,
        public string $handlerAlias,
        public int $handlerVersion,
    ) {}

    /** Create a canonical private staging reference for one queued CSV batch. */
    public static function create(string $workId, string $disk, string $handlerAlias, int $handlerVersion): self
    {
        return new self($workId, $disk, self::manifestPath($workId), $handlerAlias, $handlerVersion);
    }

    /** Derive the canonical staging path for a work manifest. */
    public static function manifestPath(string $workId): string
    {
        return 'nvl-csv/'.$workId.'/manifest.json';
    }
}

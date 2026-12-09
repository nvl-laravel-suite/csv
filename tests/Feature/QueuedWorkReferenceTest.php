<?php

declare(strict_types=1);

use Nvl\Csv\Jobs\ProcessCSVChunkJob;
use Nvl\Csv\ValueObjects\CSVWorkReference;

it('serializes only a scalar native work reference', function (): void {
    $work = CSVWorkReference::create('11111111-1111-4111-8111-111111111111', 'local', 'contacts', 1);
    $job = ProcessCSVChunkJob::fromWork($work, 0, str_repeat('a', 64));
    $payload = serialize($job);

    expect($payload)->not->toContain('rowProcessor')->not->toContain('SerializableClosure')
        ->and(unserialize($payload))->toBeInstanceOf(ProcessCSVChunkJob::class);
});

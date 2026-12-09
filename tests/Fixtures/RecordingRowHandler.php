<?php

declare(strict_types=1);

namespace Nvl\Csv\Tests\Fixtures;

use Illuminate\Support\Facades\DB;
use Nvl\Csv\Contracts\CSVRowHandler;
use Nvl\Csv\Exceptions\CSVValidationException;
use RuntimeException;

/** Writes processed CSV rows to a test probe table for queued chunk assertions. */
final readonly class RecordingRowHandler implements CSVRowHandler
{
    /** @param array<string,mixed> $row */
    public function process(array $row, int $rowNumber): void
    {
        if (($row['name'] ?? null) === 'Invalid row') {
            throw CSVValidationException::rowValidationFailed($rowNumber, ['name' => ['Handler rejected the row.']]);
        }

        if (($row['name'] ?? null) === 'Retry row' && ! DB::table('csv_queue_probes')->where('stage', 'csv-retry')->exists()) {
            DB::table('csv_queue_probes')->insert(['stage' => 'csv-retry', 'label' => 'retry']);
            throw new RuntimeException('Retry this native CSV chunk once.');
        }

        DB::table('csv_queue_probes')->insert(['stage' => 'csv-row', 'label' => $row['name']]);
    }
}

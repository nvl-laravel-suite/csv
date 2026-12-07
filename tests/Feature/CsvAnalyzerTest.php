<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Nvl\Csv\Enums\CSVDelimiterEnum;
use Nvl\Csv\Enums\CSVEncodingEnum;
use Nvl\Csv\Exceptions\CSVFileNotFoundException;
use Nvl\Csv\Exceptions\CSVParseException;
use Nvl\Csv\Services\CsvAnalyzer;
use Nvl\Csv\Services\CsvExporter;
use Nvl\Csv\Services\CsvImporter;
use Nvl\Csv\ValueObjects\CSVConfiguration;

it('rejects invalid local analysis sources before reading without disclosing paths', function (string $method, string $source): void {
    $path = $source === 'directory' ? sys_get_temp_dir() : $this->temporaryCsv("name\nAda\n");
    if ($source === 'missing') {
        $path .= '.missing';
    }
    if ($source === 'unreadable') {
        chmod($path, 0000);
        clearstatcache(true, $path);
        if (is_readable($path)) {
            chmod($path, 0600);
            $this->markTestSkipped('The current OS principal can still read a mode0000 file.');
        }
    }

    try {
        try {
            (new CsvAnalyzer)->{$method}($path);
            $this->fail('Expected the analysis source to reject before reading.');
        } catch (CSVFileNotFoundException $exception) {
            expect($exception->responseCode())->toBe('file_not_found')
                ->and($exception->getMessage())->toBe('CSV source must be a readable file.')
                ->and($exception->getContext())->toBe([])
                ->and(json_encode($exception->toArray(), JSON_THROW_ON_ERROR))->not->toContain($path);
        }
    } finally {
        if ($source === 'unreadable') {
            chmod($path, 0600);
        }
    }
})->with(['analyze', 'quickAnalyze'])->with(['directory', 'missing', 'unreadable']);

it('retains readable local files and file URIs as analysis sources', function (string $method, bool $uri): void {
    $path = $this->temporaryCsv("name\nAda\n");
    $result = (new CsvAnalyzer)->{$method}($uri ? 'file://'.$path : $path);

    expect($result['headers'])->toBe(['name'])
        ->and($result['column_count'])->toBe(1)
        ->and($result[$method === 'analyze' ? 'row_count' : 'sample_rows'])->toBe(1);
})->with(['analyze', 'quickAnalyze'])->with([false, true]);

it('rejects missing disk paths and directories before analysis metadata reads', function (string $source): void {
    Storage::fake('invalid-analysis');
    $path = 'incoming/private-'.$source;
    if ($source === 'directory') {
        Storage::disk('invalid-analysis')->makeDirectory($path);
    }

    try {
        (new CsvAnalyzer)->analyzeDisk('invalid-analysis', $path);
        $this->fail('Expected a regular file on the analysis disk.');
    } catch (CSVFileNotFoundException $exception) {
        expect($exception->responseCode())->toBe('file_not_found')
            ->and($exception->getMessage())->toBe('CSV source must be a readable file.')
            ->and($exception->getContext())->toBe([])
            ->and(json_encode($exception->toArray(), JSON_THROW_ON_ERROR))->not->toContain($path);
    }
})->with(['directory', 'missing']);

it('analyzes standard quoted fields ending in a backslash', function (): void {
    $path = $this->temporaryCsv("path,label\n\"folder,\\\",first\nplain,second\n");
    $result = (new CsvAnalyzer)->analyze($path);

    expect($result['row_count'])->toBe(2)
        ->and($result['column_count'])->toBe(2)
        ->and($result['inconsistent_row_count'])->toBe(0);
});

it('detects dialect, types, duplicates, quality issues, and recommendations', function (): void {
    $path = $this->temporaryCsv(
        "id;name;amount;active;created_at\r\n".
        "1;\"Doe, Jane\";10.50;yes;2026-01-01\r\n".
        "2;John;20;no;2026-01-02\r\n".
        "2;John;30;yes;2026-01-03\r\n".
        ";;;;\r\n".
        "4;Only two\r\n",
    );

    $result = (new CsvAnalyzer)->analyze($path);

    expect($result['detected_delimiter'])->toBe(CSVDelimiterEnum::SEMICOLON)
        ->and($result['detected_encoding'])->toBe(CSVEncodingEnum::UTF8)
        ->and($result['line_ending'])->toBe('CRLF')
        ->and($result['row_count'])->toBe(5)
        ->and($result['column_count'])->toBe(5)
        ->and($result['empty_row_count'])->toBe(1)
        ->and($result['inconsistent_row_count'])->toBe(1)
        ->and($result['column_analysis']['amount']['type'])->toBe('numeric')
        ->and($result['column_analysis']['active']['type'])->toBe('boolean')
        ->and($result['column_analysis']['created_at']['type'])->toBe('date')
        ->and($result['duplicate_analysis']['id'])->toBeGreaterThan(0)
        ->and($result['issues'] !== [])->toBeTrue()
        ->and($result['issues'])->not->toBeEmpty()
        ->and($result['detected_delimiter']->value)->toBe('semicolon')
        ->and($result['column_count'])->toBe(5);
});

it('resets analyzer state between full and quick analyses', function (): void {
    $first = $this->temporaryCsv("id,name\n1,A\n2,B\n");
    $second = $this->temporaryCsv("code|value\nx|10\n");
    $analyzer = new CsvAnalyzer;

    $firstResult = $analyzer->analyze($first);
    $secondResult = $analyzer->analyze($second);
    $quick = $analyzer->quickAnalyze($first);

    expect($firstResult['row_count'])->toBe(2)
        ->and($secondResult['row_count'])->toBe(1)
        ->and($secondResult['headers'])->toBe(['code', 'value'])
        ->and($secondResult['detected_delimiter'])->toBe(CSVDelimiterEnum::PIPE)
        ->and($quick['sample_rows'])->toBe(2)
        ->and($quick['headers'])->toBe(['id', 'name']);
});

it('analyzes storage streams without requiring a local disk path', function (): void {
    Storage::fake('analysis');
    Storage::disk('analysis')->put('incoming/data.csv', "id\tname\n1\tRemote\n");

    $result = (new CsvAnalyzer)->analyzeDisk('analysis', 'incoming/data.csv');

    expect($result['file_path'])->toBe('analysis://incoming/data.csv')
        ->and($result['detected_delimiter'])->toBe(CSVDelimiterEnum::TAB)
        ->and($result['row_count'])->toBe(1)
        ->and($result['validity_score'] > 0)->toBeTrue()
        ->and($result['inconsistent_row_count'] === 0)->toBeTrue();
});

it('detects and decodes variable-length Unicode BOMs', function (): void {
    $utf8Path = $this->temporaryCsv("\xEF\xBB\xBFid,name\n1,UTF8\n");
    $utf16Path = $this->temporaryCsv(
        "\xFF\xFE".mb_convert_encoding("id,name\n1,UTF16\n", 'UTF-16LE', 'UTF-8'),
    );

    $utf8 = (new CsvAnalyzer)->analyze($utf8Path);
    $utf16 = (new CsvAnalyzer)->analyze($utf16Path);

    expect($utf8['has_bom'])->toBeTrue()
        ->and($utf8['detected_encoding'])->toBe(CSVEncodingEnum::UTF8_BOM)
        ->and($utf8['headers'])->toBe(['id', 'name'])
        ->and($utf16['has_bom'])->toBeTrue()
        ->and($utf16['detected_encoding'])->toBe(CSVEncodingEnum::UTF16_LE)
        ->and($utf16['headers'])->toBe(['id', 'name'])
        ->and($utf16['sample_data'])->not->toBeEmpty();
});

it('estimates large inputs and recommends chunked processing', function (): void {
    $contents = "id,value\n";
    for ($index = 1; $index <= 10001; $index++) {
        $contents .= "{$index},value-{$index}\n";
    }

    $result = (new CsvAnalyzer)->analyze($this->temporaryCsv($contents));

    expect($result['row_count'])->toBeGreaterThanOrEqual(10000)
        ->and($result['requires_chunking'])->toBeTrue()
        ->and($result['recommended_chunk_size'])->toBeGreaterThanOrEqual(100)
        ->and($result['analysis_time'])->toBeGreaterThanOrEqual(0.0);
});

it('scores large files from analyzed rows instead of diluting sampled issues', function (): void {
    $rows = ["id,name\n", "1\n"];
    for ($index = 2; $index <= 10001; $index++) {
        $rows[] = "{$index},Name {$index}\n";
    }

    $result = (new CsvAnalyzer)->analyze($this->temporaryCsv(implode('', $rows)));

    expect($result['row_count'])->toBeGreaterThanOrEqual(10000)
        ->and($result['inconsistent_row_count'])->toBe(1)
        ->and($result['validity_score'])->toBe(99.99);
});

it('classifies binary boolean columns as boolean rather than numeric', function (): void {
    $result = (new CsvAnalyzer)->analyze(
        $this->temporaryCsv("id,active\n1,1\n2,0\n3,1\n"),
    );

    expect($result['column_analysis']['active']['type'])->toBe('boolean');
});

it('detects delimiters across quoted fields containing embedded newlines', function (): void {
    $result = (new CsvAnalyzer)->analyze(
        $this->temporaryCsv("id;description\n1;\"first line\nsecond line\"\n2;plain\n"),
    );

    expect($result['detected_delimiter'])->toBe(CSVDelimiterEnum::SEMICOLON)
        ->and($result['row_count'])->toBe(2);
});

it('reports empty files and missing sources accurately', function (): void {
    expect(fn () => (new CsvAnalyzer)->analyze('/definitely/missing.csv'))
        ->toThrow(CSVFileNotFoundException::class);

    Storage::fake('missing-analysis');
    expect(fn () => (new CsvAnalyzer)->analyzeDisk('missing-analysis', 'missing.csv'))
        ->toThrow(CSVFileNotFoundException::class);

    $result = (new CsvAnalyzer)->analyze($this->temporaryCsv(''));

    expect($result['validity_score'] > 0)->toBeFalse()
        ->and($result['issues'])->not->toBeEmpty()
        ->and($result['requires_chunking'])->toBeFalse();
});

it('bounds analysis when sampled records are empty', function (): void {
    $path = $this->temporaryCsv("id,name\n".str_repeat(",\n", 12000)."1,Ada\n");

    $analysis = (new CsvAnalyzer)->analyze($path);

    expect($analysis['metadata']['analyzed_rows'])->toBe(10000)
        ->and($analysis['empty_row_count'])->toBe(10000);
});

it('rejects analysis of a source whose final quoted field is never closed', function (): void {
    $path = $this->temporaryCsv("id,name\n1,\"Ada\n2,Bob\n");

    expect(fn () => (new CsvAnalyzer)->analyze($path))
        ->toThrow(CSVParseException::class, 'unterminated quoted field');
});

it('returns a reusable delimiter character from quickAnalyze', function (CSVDelimiterEnum $expectedDelimiter): void {
    $char = $expectedDelimiter->getCharacter();
    $path = $this->temporaryCsv("id{$char}name\n1{$char}Ada\n2{$char}Bob\n");

    $quick = (new CsvAnalyzer)->quickAnalyze($path);

    expect($quick['delimiter'])->toBe($char)
        ->and(CSVDelimiterEnum::fromCharacter($quick['delimiter']))->toBe($expectedDelimiter)
        ->and((new CSVConfiguration(delimiter: $quick['delimiter']))->delimiter)->toBe($char);

    $imported = iterator_to_array(
        CsvImporter::make()
            ->fromFile($path)
            ->withOptions(['delimiter' => $quick['delimiter'], 'encoding' => $quick['encoding']])
            ->stream(),
        false,
    );

    expect($imported)->toBe([
        ['id' => '1', 'name' => 'Ada'],
        ['id' => '2', 'name' => 'Bob'],
    ]);

    $exported = CsvExporter::make()->export($imported, [
        'delimiter' => $quick['delimiter'],
        'headings' => ['id', 'name'],
        'fields' => ['id', 'name'],
    ]);

    expect($exported)->toBe("id{$char}name\n1{$char}Ada\n2{$char}Bob\n");
})->with(CSVDelimiterEnum::cases());

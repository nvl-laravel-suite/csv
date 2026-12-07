<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Nvl\Csv\Enums\CSVDelimiterEnum;
use Nvl\Csv\Enums\CSVEncodingEnum;
use Nvl\Csv\Enums\CSVExportFormatEnum;
use Nvl\Csv\Exceptions\CSVConfigurationException;
use Nvl\Csv\Exceptions\CSVMemoryException;
use Nvl\Csv\Services\CsvExporter;
use Nvl\Csv\Tests\Fixtures\CsvExportRecord;
use Nvl\Csv\ValueObjects\CSVConfiguration;

beforeEach(function (): void {
    Storage::fake('csv-exports');
});

enum CSVFormulaPayload: string
{
    case Injected = '=SUM(1,2)';
}

it('round trips quotes and backslashes through standard CSV readers', function (?CSVExportFormatEnum $format): void {
    $options = [
        'disk' => 'csv-exports',
        'filename' => 'escaping.csv',
        'path' => '',
        'includeHeaders' => false,
    ];
    $options = $format === null
        ? array_merge([], $options)
        : [...$options, 'format' => $format];
    $row = ['quote' => 'say "hello"', 'path' => 'folder,\\', 'escaped' => 'before\\"after'];

    CsvExporter::make()->withOptions(csvOptions($options))->fromArray([$row]);

    $contents = Storage::disk('csv-exports')->get('escaping.csv');
    if (str_starts_with($contents, "\xEF\xBB\xBF")) {
        $contents = substr($contents, 3);
    }

    $stream = fopen('php://temp', 'w+');
    fwrite($stream, $contents);
    rewind($stream);

    try {
        expect(fgetcsv($stream, 0, $format?->getDelimiter() ?? ',', '"', ''))->toBe(array_values($row));
    } finally {
        fclose($stream);
    }
})->with([null, ...CSVExportFormatEnum::cases()]);

it('exports arrays with DTO-controlled dialect, headings, fields, and BOM', function (): void {
    $options = csvOptions([
        'disk' => 'csv-exports',
        'path' => 'reports',
        'filename' => 'people.csv',
        'format' => CSVExportFormatEnum::RFC4180,
        'delimiter' => CSVDelimiterEnum::SEMICOLON,
        'includeBom' => true,
        'includeHeaders' => true,
        'headings' => ['Name', 'City'],
        'fields' => ['profile.name', 'city'],
    ]);

    $result = CsvExporter::make()
        ->withOptions($options)
        ->fromArray([
            ['profile' => ['name' => 'Jane'], 'city' => 'Sofia'],
            ['profile' => ['name' => 'John'], 'city' => 'Plovdiv'],
        ]);

    $contents = Storage::disk('csv-exports')->get('reports/people.csv');

    expect($contents)->toStartWith("\xEF\xBB\xBF")
        ->and($contents)->toContain("Name;City\r\n")
        ->and($contents)->toContain("Jane;Sofia\r\n")
        ->and($result['row_count'] > 0)->toBeTrue()
        ->and($result['row_count'])->toBe(2)
        ->and($result['column_count'])->toBe(2)
        ->and($result['file_size'] > 0)->toBeTrue()
        ->and($result['metadata']['storage_path'])->toBe('reports/people.csv')
        ->and($result['row_count'] > 0)->toBeTrue();
});

it('preserves closure field extractors and index configuration', function (): void {
    $result = CsvExporter::make()
        ->configure(CSVConfiguration::excel()->withIncludeIndex())
        ->disk('csv-exports')
        ->path('computed')
        ->filename('computed.csv')
        ->headings(['Label', 'Total'])
        ->fields([
            'label',
            fn (array $row): int => $row['quantity'] * $row['price'],
        ])
        ->fromArray([
            ['label' => 'First', 'quantity' => 2, 'price' => 5],
        ]);

    $contents = Storage::disk('csv-exports')->get('computed/computed.csv');

    expect($contents)->toStartWith("\xEF\xBB\xBF")
        ->and($contents)->toContain("#,Label,Total\r\n")
        ->and($contents)->toContain("1,First,10\r\n")
        ->and($result['column_count'])->toBe(3);
});

it('streams UTF-16 output as one consistently encoded file', function (): void {
    $options = csvOptions([
        'disk' => 'csv-exports',
        'filename' => 'utf16.csv',
        'encoding' => CSVEncodingEnum::UTF16_LE,
        'headings' => ['Name', 'City'],
        'fields' => ['name', 'city'],
    ]);

    CsvExporter::make()
        ->withOptions($options)
        ->fromArray([['name' => 'Иван', 'city' => 'София']]);

    $contents = Storage::disk('csv-exports')->get('utf16.csv');
    $decoded = mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16LE');

    expect($contents)->toStartWith("\xFF\xFE")
        ->and($decoded)->toContain("Name,City\n")
        ->and($decoded)->toContain("Иван,София\n");
});

it('writes encoded rows to an open caller stream as the iterable advances', function (): void {
    $destination = fopen('php://temp', 'w+b');
    $options = ['encoding' => CSVEncodingEnum::UTF16_LE, 'fields' => ['label'], 'headings' => ['Name']];
    $rows = (function () use ($destination): Generator {
        yield ['label' => 'Иван'];
        expect(ftell($destination))->toBeGreaterThan(2);
        yield ['label' => '=1+1'];
    })();

    try {
        $exporter = CsvExporter::make();
        $result = $exporter->writeToResource($destination, $rows, $options);

        expect($result)->toMatchArray(['row_count' => 2, 'column_count' => 1, 'errors' => [], 'warnings' => []])
            ->and(is_resource($destination))->toBeTrue();
        rewind($destination);
        expect(stream_get_contents($destination))->toBe($exporter->export([['label' => 'Иван'], ['label' => '=1+1']], $options));
    } finally {
        fclose($destination);
    }
});

it('leaves a failed caller stream open without retaining the export encoding filter', function (): void {
    $destination = fopen('php://temp', 'w+b');
    $rows = (function (): Generator {
        yield ['label' => 'First'];

        throw new RuntimeException('Source interrupted');
    })();

    try {
        expect(fn () => CsvExporter::make()->writeToResource($destination, $rows, ['encoding' => CSVEncodingEnum::UTF16_LE]))
            ->toThrow(RuntimeException::class, 'Source interrupted');
        expect(fwrite($destination, 'plain'))->toBe(5);
        rewind($destination);
        expect(stream_get_contents($destination))->toEndWith('plain');
    } finally {
        fclose($destination);
    }
});

it('exports collections and callback-provided streams', function (): void {
    $collectionResult = CsvExporter::make()
        ->disk('csv-exports')
        ->filename('collection.csv')
        ->headings(['ID', 'Name'])
        ->fields(['id', 'name'])
        ->fromCollection(new Collection([
            ['id' => 1, 'name' => 'One'],
            ['id' => 2, 'name' => 'Two'],
        ]));

    $streamResult = CsvExporter::make()
        ->disk('csv-exports')
        ->filename('stream.csv')
        ->headings(['ID'])
        ->fields(['id'])
        ->stream(function (Closure $write): void {
            $write([['id' => 1], ['id' => 2]]);
            $write(new Collection([['id' => 3]]));
        });

    expect($collectionResult['row_count'])->toBe(2)
        ->and($streamResult['row_count'])->toBe(3)
        ->and(Storage::disk('csv-exports')->get('exports/stream.csv'))->toContain("3\n");
});

it('exports Eloquent queries in bounded chunks', function (): void {
    Schema::create('csv_export_records', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    CsvExportRecord::query()->insert([
        ['name' => 'One'],
        ['name' => 'Two'],
        ['name' => 'Three'],
    ]);

    $result = CsvExporter::make()
        ->configure(CSVConfiguration::default()->withChunkSize(2))
        ->disk('csv-exports')
        ->filename('query.csv')
        ->headings(['ID', 'Name'])
        ->fields(['id', 'name'])
        ->fromQuery(CsvExportRecord::query()->orderBy('id'));

    expect($result['row_count'])->toBe(3)
        ->and(Storage::disk('csv-exports')->get('exports/query.csv'))->toContain("3,Three\n");
});

it('supports chunked arrays, headerless files, and empty export results', function (): void {
    $headerless = CsvExporter::make()
        ->configure(new CSVConfiguration(includeHeaders: false))
        ->disk('csv-exports')
        ->filename('headerless.csv')
        ->fields(['id'])
        ->chunked(1)
        ->fromArray([['id' => 1], ['id' => 2]]);

    $empty = CsvExporter::make()
        ->disk('csv-exports')
        ->filename('empty.csv')
        ->headings(['ID'])
        ->fromArray([]);

    expect(Storage::disk('csv-exports')->get('exports/headerless.csv'))->toBe("1\n2\n")
        ->and($headerless['row_count'])->toBe(2)
        ->and($empty['row_count'] > 0)->toBeFalse()
        ->and($empty['errors'] !== [])->toBeFalse()
        ->and((float) ($empty['row_count'] / max(1, $empty['processing_time'])))->toBe(0.0)
        ->and($empty['row_count'] > 0)->toBeFalse();
});

it('infers headings and serializes common PHP value objects predictably', function (): void {
    $stringable = new class implements Stringable
    {
        public function __toString(): string
        {
            return 'display value';
        }
    };

    CsvExporter::make()
        ->disk('csv-exports')
        ->filename('inferred.csv')
        ->fromArray([[
            'created_at' => new DateTimeImmutable('2026-01-02T03:04:05+02:00'),
            'label' => $stringable,
            'state' => CSVEncodingEnum::UTF8,
        ]]);

    expect(Storage::disk('csv-exports')->get('exports/inferred.csv'))->toBe(
        "created_at,label,state\n2026-01-02T03:04:05+02:00,\"display value\",UTF-8\n",
    );
});

it('keeps inferred field order across rows and resets it between exports', function (): void {
    $export = CsvExporter::make()
        ->disk('csv-exports')
        ->filename('inferred-order.csv');

    $export->stream(function (Closure $write): void {
        $write([['name' => 'Ada', 'email' => 'ada@example.test']]);
        $write([
            ['email' => 'bob@example.test', 'name' => 'Bob'],
            ['name' => 'Cora', 'extra' => 'ignored'],
        ]);
    });

    expect(Storage::disk('csv-exports')->get('exports/inferred-order.csv'))->toBe(
        "name,email\nAda,ada@example.test\nBob,bob@example.test\nCora,\n",
    );

    $export->fromArray([['city' => 'Sofia']]);

    expect(Storage::disk('csv-exports')->get('exports/inferred-order.csv'))->toBe("city\nSofia\n");
});

it('does not write a UTF-8 BOM for legacy single-byte encodings', function (): void {
    $options = csvOptions([
        'disk' => 'csv-exports',
        'filename' => 'latin.csv',
        'encoding' => CSVEncodingEnum::ISO_8859_1,
        'includeBom' => true,
        'headings' => ['Name'],
        'fields' => ['name'],
    ]);

    CsvExporter::make()->withOptions($options)->fromArray([['name' => 'André']]);

    $contents = Storage::disk('csv-exports')->get('latin.csv');
    expect($contents)->not->toStartWith("\xEF\xBB\xBF")
        ->and(mb_convert_encoding($contents, 'UTF-8', 'ISO-8859-1'))->toBe("Name\nAndré\n");
});

it('rejects invalid disks and unsupported row values', function (): void {
    expect(fn () => CsvExporter::make()->disk('missing-disk'))
        ->toThrow(CSVConfigurationException::class);

    $resource = fopen('php://temp', 'r+');
    expect($resource)->not->toBeFalse();

    try {
        expect(fn () => CsvExporter::make()
            ->disk('csv-exports')
            ->filename('invalid.csv')
            ->fromArray([['resource' => $resource]]))
            ->toThrow(InvalidArgumentException::class);
    } finally {
        if (is_resource($resource)) {
            fclose($resource);
        }
    }
});

it('escapes spreadsheet formulas by default and honors explicit reject or allow policy', function (): void {
    $row = ['value' => '=SUM(1,2)'];

    $escaped = CsvExporter::make()->export([$row], ['headings' => ['value']]);
    expect($escaped)->toContain("'=SUM(1,2)");

    expect(fn (): string => CsvExporter::make()->export([$row], [
        'headings' => ['value'], 'formula_policy' => 'reject',
    ]))->toThrow(CSVConfigurationException::class);

    $allowed = CsvExporter::make()->export([$row], [
        'headings' => ['value'], 'formula_policy' => 'allow',
    ]);
    expect($allowed)->toContain('=SUM(1,2)')->not->toContain("'=SUM(1,2)");
});

it('applies formula policy after converting stringable and backed enum cells', function (): void {
    $stringable = new class implements Stringable
    {
        public function __toString(): string
        {
            return '=SUM(1,2)';
        }
    };
    $rows = [['text' => $stringable, 'enum' => CSVFormulaPayload::Injected]];

    $escaped = CsvExporter::make()->export($rows, ['headings' => ['text', 'enum']]);
    expect(str_getcsv(explode("\n", $escaped)[1]))->toBe(["'=SUM(1,2)", "'=SUM(1,2)"]);

    expect(fn (): string => CsvExporter::make()->export($rows, [
        'headings' => ['text', 'enum'], 'formula_policy' => 'reject',
    ]))->toThrow(CSVConfigurationException::class);
});

it('preserves typed negative numbers while guarding untrusted numeric strings', function (string $policy): void {
    $csv = CsvExporter::make()->export([['integer' => -5, 'decimal' => -2.5]], [
        'headings' => ['integer', 'decimal'], 'formula_policy' => $policy,
    ]);

    expect(str_getcsv(explode("\n", $csv)[1], escape: ''))->toBe(['-5', '-2.5']);

    if ($policy === 'reject') {
        expect(fn (): string => CsvExporter::make()->export([['value' => '-5']], [
            'headings' => ['value'], 'formula_policy' => $policy,
        ]))->toThrow(CSVConfigurationException::class);
    } else {
        $text = CsvExporter::make()->export([['value' => '-5']], [
            'headings' => ['value'], 'formula_policy' => $policy,
        ]);
        expect(str_getcsv(explode("\n", $text)[1], escape: ''))->toBe(["'-5"]);
    }
})->with(['escape', 'reject']);

it('applies formula policy to explicit and inferred headings', function (): void {
    $explicit = CsvExporter::make()->export([['value' => 'safe']], ['headings' => ['=EXPLOIT()']]);
    $inferred = CsvExporter::make()->export([['=EXPLOIT()' => 'safe']], []);

    expect(str_getcsv(explode("\n", $explicit)[0]))->toBe(["'=EXPLOIT()"])
        ->and(str_getcsv(explode("\n", $inferred)[0]))->toBe(["'=EXPLOIT()"]);

    expect(fn (): string => CsvExporter::make()->export([['value' => 'safe']], [
        'headings' => ['=EXPLOIT()'], 'formula_policy' => 'reject',
    ]))->toThrow(CSVConfigurationException::class);
    expect(fn (): string => CsvExporter::make()->export([['=EXPLOIT()' => 'safe']], [
        'formula_policy' => 'reject',
    ]))->toThrow(CSVConfigurationException::class);
});

it('checks the byte budget before materializing a native string export', function (): void {
    $value = str_repeat('a', 512 * 1024);
    $budget = memory_get_usage(true) + 128 * 1024;

    expect(fn (): string => CsvExporter::make()->export([['value' => $value]], [
        'headings' => ['value'], 'memory_limit' => $budget,
    ]))->toThrow(CSVMemoryException::class);
});

it('preserves leading and trailing whitespace in exported string cells', function (): void {
    $rows = [[
        'padded' => '  padded value  ',
        'tabs' => "\tindented\t",
        'formula_with_space' => ' =SUM(1,2)',
    ]];
    $options = [
        'headings' => ['padded', 'tabs', 'formula_with_space'],
        'fields' => ['padded', 'tabs', 'formula_with_space'],
    ];

    $exported = CsvExporter::make()->export($rows, $options);

    $stream = fopen('php://temp', 'r+');
    fwrite($stream, $exported);
    rewind($stream);

    try {
        expect(fgetcsv($stream, 0, ',', '"', ''))->toBe(['padded', 'tabs', 'formula_with_space'])
            ->and(fgetcsv($stream, 0, ',', '"', ''))->toBe(['  padded value  ', "\tindented\t", "' =SUM(1,2)"]);
    } finally {
        fclose($stream);
    }

    $destination = fopen('php://temp', 'w+b');
    try {
        CsvExporter::make()->writeToResource($destination, $rows, $options);
        rewind($destination);
        expect(stream_get_contents($destination))->toBe($exported);
    } finally {
        fclose($destination);
    }

    CsvExporter::make()
        ->disk('csv-exports')
        ->filename('whitespace.csv')
        ->headings($options['headings'])
        ->fields($options['fields'])
        ->fromArray($rows);

    expect(Storage::disk('csv-exports')->get('exports/whitespace.csv'))->toBe($exported);
});

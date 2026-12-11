<?php

use Filament\Actions\Imports\ContentGenerators\CsvImportFailureContentGenerator;
use Filament\Actions\Imports\Downloaders\CsvDownloader;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use League\Csv\Bom;
use League\Csv\Reader;
use League\Csv\Writer;

uses(TestCase::class, RefreshDatabase::class);

class TestCsvImportFailureContentGeneratorImporter extends Importer
{
    public static function getColumns(): array
    {
        return [];
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        return '';
    }
}

it('writes failed import rows', function (): void {
    $user = User::factory()->create();

    $import = Import::create([
        'file_name' => 'products.csv',
        'file_path' => 'products.csv',
        'importer' => TestCsvImportFailureContentGeneratorImporter::class,
        'total_rows' => 2,
        'user_id' => $user->getKey(),
    ]);

    $import->failedRows()->createMany([
        [
            'data' => ['name' => 'Alpha'],
            'validation_error' => 'Invalid name',
        ],
        [
            'data' => ['name' => 'Beta'],
            'validation_error' => null,
        ],
    ]);

    $csv = Writer::createFromFileObject(new SplTempFileObject);

    app(CsvImportFailureContentGenerator::class)($import, $csv);

    expect($csv->getOutputBOM())->toBe(Bom::Utf8->value);

    $reader = Reader::createFromString($csv->toString());
    $reader->setHeaderOffset(0);

    expect(array_values(iterator_to_array($reader->getRecords())))->toBe([
        [
            'name' => 'Alpha',
            'error' => 'Invalid name',
        ],
        [
            'name' => 'Beta',
            'error' => 'System error, please contact support.',
        ],
    ]);
});

it('replaces the error column of a failed rows CSV that is imported again', function (string $locale, array $originalErrorData): void {
    app()->setLocale($locale);
    $errorHeader = __('filament-actions::import.failure_csv.error_header');

    $import = Import::create([
        'file_name' => 'products.csv',
        'file_path' => 'products.csv',
        'importer' => TestCsvImportFailureContentGeneratorImporter::class,
        'total_rows' => 2,
        'user_id' => User::factory()->create()->getKey(),
    ]);

    $import->failedRows()->createMany([
        [
            'data' => ['name' => 'Alpha', $errorHeader => 'Previous error', 'description' => 'First description', ...$originalErrorData],
            'validation_error' => 'Invalid name',
        ],
        [
            'data' => ['name' => 'Beta', $errorHeader => 'Another previous error', 'description' => 'Second description', ...$originalErrorData],
            'validation_error' => null,
        ],
    ]);

    $csv = Writer::createFromFileObject(new SplTempFileObject);

    app(CsvImportFailureContentGenerator::class)($import, $csv);

    $reader = Reader::createFromString($csv->toString());
    $reader->setHeaderOffset(0);

    expect(array_values(iterator_to_array($reader->getRecords())))->toEqual([
        ['name' => 'Alpha', 'description' => 'First description', ...$originalErrorData, $errorHeader => 'Invalid name'],
        ['name' => 'Beta', 'description' => 'Second description', ...$originalErrorData, $errorHeader => __('filament-actions::import.failure_csv.system_error')],
    ]);
})->with([
    'English' => ['en', []],
    'German with an unrelated English error column' => ['de', ['error' => 'Original value']],
]);

it('preserves source column keys for custom CSV formatters', function (): void {
    $import = Import::create([
        'file_name' => 'products.csv',
        'file_path' => 'products.csv',
        'importer' => TestCsvImportFailureContentGeneratorImporter::class,
        'total_rows' => 1,
        'user_id' => User::factory()->create()->getKey(),
    ]);

    $import->failedRows()->create([
        'data' => ['name' => 'Alpha', 'description' => 'Original description', 'error' => 'Previous error'],
        'validation_error' => 'Invalid name',
    ]);

    $csv = Writer::createFromFileObject(new SplTempFileObject);
    $csv->addFormatter(static function (array $record): array {
        if (isset($record['name'])) {
            $record['name'] = strtoupper($record['name']);
        }

        if (isset($record['error'])) {
            $record['error'] = strtoupper($record['error']);
        }

        return $record;
    });

    app(CsvImportFailureContentGenerator::class)($import, $csv);

    $reader = Reader::createFromString($csv->toString());
    $reader->setHeaderOffset(0);

    expect(array_values(iterator_to_array($reader->getRecords())))->toEqual([
        ['name' => 'ALPHA', 'description' => 'Original description', 'error' => 'INVALID NAME'],
    ]);
});

it('preserves failed CSV cells with default and custom downloaders', function (bool $customWriter, bool $preventFormulaInjection): void {
    $import = Import::create([
        'file_name' => 'products.csv',
        'file_path' => 'products.csv',
        'importer' => TestCsvImportFailureContentGeneratorImporter::class,
        'total_rows' => 2,
        'user_id' => User::factory()->create()->getKey(),
    ]);
    $data = [
        'name' => 'quote\\",;CELL_MARKER',
        'path\\";HEADER_MARKER' => 'trailing,;slash\\',
        'description' => "line one\r\nline two",
        'ordinary' => 'NEIGHBOR_MARKER',
        'protected' => "\tINERT_MARKER",
    ];
    $error = 'error\\",;ERROR_MARKER';
    $import->failedRows()->create(['data' => $data, 'validation_error' => $error]);
    $import->failedRows()->create(['data' => array_fill_keys(array_keys($data), 'LAST_RECORD'), 'validation_error' => null]);

    TestCsvImportFailureContentGeneratorImporter::preventFormulaInjection($preventFormulaInjection);

    try {
        if ($customWriter) {
            $csv = Writer::from(new SplTempFileObject);
            $csv->setDelimiter(';');
            app(CsvImportFailureContentGenerator::class)($import, $csv);
            $content = $csv->toString();
        } else {
            $response = app(CsvDownloader::class)($import);
            ob_start();
            $response->sendContent();
            $content = ob_get_clean();
        }
    } finally {
        TestCsvImportFailureContentGeneratorImporter::preventFormulaInjection(false);
    }

    $reader = Reader::fromString($content);
    $reader->setEscape('');
    $reader->setDelimiter($customWriter ? ';' : ',');

    $headers = $reader->fetchOne();

    if ($preventFormulaInjection) {
        $data['protected'] = "'\tINERT_MARKER";
    }

    expect(str_starts_with($content, Bom::Utf8->value))->toBeTrue()
        ->and($headers)->toEqualCanonicalizing([...array_keys($data), 'error'])
        ->and(array_values(iterator_to_array($reader->getRecords())))->toBe([
            $headers,
            array_map(static fn (string $header): string => ($header === 'error') ? $error : $data[$header], $headers),
            [...array_fill(0, count($data), 'LAST_RECORD'), 'System error, please contact support.'],
        ]);
})->with([false, true])->with([false, true]);

it('prefixes cells that begin with a byte order mark in the failure CSV', function (bool $customWriter): void {
    $import = Import::create([
        'file_name' => 'products.csv',
        'file_path' => 'products.csv',
        'importer' => TestCsvImportFailureContentGeneratorImporter::class,
        'total_rows' => 1,
        'user_id' => User::factory()->create()->getKey(),
    ]);
    $import->failedRows()->create([
        'data' => ["\u{FEFF}=HEADER_MARKER" => "\u{FEFF}=CELL_MARKER"],
        'validation_error' => 'Invalid name',
    ]);

    TestCsvImportFailureContentGeneratorImporter::preventFormulaInjection();

    try {
        if ($customWriter) {
            $csv = Writer::from(new SplTempFileObject);
            app(CsvImportFailureContentGenerator::class)($import, $csv);
            $content = $csv->toString();
        } else {
            $response = app(CsvDownloader::class)($import);
            ob_start();
            $response->sendContent();
            $content = ob_get_clean();
        }
    } finally {
        TestCsvImportFailureContentGeneratorImporter::preventFormulaInjection(false);
    }

    $reader = Reader::fromString($content);
    $reader->setEscape('');

    expect(str_starts_with($content, Bom::Utf8->value . "'"))->toBeTrue()
        ->and(array_values(iterator_to_array($reader->getRecords())))->toBe([
            ["'\u{FEFF}=HEADER_MARKER", 'error'],
            ["'\u{FEFF}=CELL_MARKER", 'Invalid name'],
        ]);
})->with([false, true]);

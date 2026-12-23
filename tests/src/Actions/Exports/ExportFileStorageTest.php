<?php

use AnourValar\EloquentSerialize\Facades\EloquentSerializeFacade;
use Filament\Actions\Exports\ContentGenerators\XlsxExportContentGenerator;
use Filament\Actions\Exports\Downloaders\CsvDownloader;
use Filament\Actions\Exports\Downloaders\XlsxDownloader;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Jobs\CreateXlsxFile;
use Filament\Actions\Exports\Jobs\ExportCsv;
use Filament\Actions\Exports\Jobs\PrepareCsvExport;
use Filament\Actions\Exports\Models\Export;
use Filament\Tests\Actions\TestCase;
use Filament\Tests\Fixtures\Exports\WorkerPostExporter;
use Filament\Tests\Fixtures\FakeS3Disk;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Casts\AsStringable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use League\Csv\Reader as CsvReader;
use League\Flysystem\UnableToWriteFile;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Options as XlsxReaderOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

uses(TestCase::class);

it('rejects stored export names that resolve outside their export directory', function (string $operation): void {
    $disk = Storage::fake('local');
    $export = Export::create([
        'user_id' => auth()->id(),
        'exporter' => WorkerPostExporter::class,
        'file_disk' => 'local',
        'file_name' => '../neighbor/posts',
        'total_rows' => 0,
    ]);
    $disk->put($export->getFileDirectory() . '/headers.csv', "Title\n");
    $disk->put('filament_exports/neighbor/posts.xlsx', 'Neighbor export');
    $filesBefore = $disk->allFiles();

    expect(fn () => match ($operation) {
        'create' => (new CreateXlsxFile($export, ['title' => 'Title']))->handle(),
        'download XLSX' => app(XlsxDownloader::class)($export),
        'download CSV' => app(CsvDownloader::class)($export),
    })
        ->toThrow(InvalidArgumentException::class, 'The file name must be a relative path to a file within the configured directory.');

    expect($disk->allFiles())->toBe($filesBefore)
        ->and($disk->get('filament_exports/neighbor/posts.xlsx'))->toBe('Neighbor export');
})->with(['create', 'download XLSX', 'download CSV']);

it('creates and downloads XLSX files using safe normalized descendant names', function (bool $isRemote): void {
    $disk = $isRemote ? FakeS3Disk::make() : Storage::fake('local');
    Storage::set('local', $disk);
    $export = Export::create([
        'user_id' => auth()->id(),
        'exporter' => WorkerPostExporter::class,
        'file_disk' => 'local',
        'file_name' => 'nested\\drafts/..\\posts',
        'total_rows' => 1,
    ]);
    $directory = $export->getFileDirectory();
    $disk->put($directory . '/headers.csv', "Title\n");
    $disk->put($directory . '/0000000000000001.csv', "Own export\n");
    $path = $directory . '/nested/posts.xlsx';

    (new CreateXlsxFile($export, ['title' => 'Title']))->handle();

    $readerDisk = Storage::fake('xlsx-reader');
    $readerDisk->put('download.xlsx', $disk->get($path));
    $reader = new XlsxReader;
    $reader->open($readerDisk->path('download.xlsx'));
    $rows = [];

    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
    } finally {
        $reader->close();
    }

    expect($rows)->toBe([['Title'], ['Own export']]);
    $response = app(XlsxDownloader::class)($export);
    ob_start();
    $response->sendContent();
    $contents = ob_get_clean();

    expect($contents)->toBe($disk->get($path))
        ->and($response->headers->get('Content-Disposition'))->toContain('filename=posts.xlsx');

    $disk->delete($path);
    $response = app(XlsxDownloader::class)($export);

    expect($response->headers->get('Content-Disposition'))->toContain('filename=posts.xlsx');
    ob_start();
    $response->sendContent();
    $contents = ob_get_clean();
    expect($contents)->toStartWith('PK');

    $response = app(CsvDownloader::class)($export);
    ob_start();
    $response->sendContent();
    $contents = ob_get_clean();

    expect($contents)->toBe("Title\nOwn export\n")
        ->and($response->headers->get('Content-Disposition'))->toContain('filename=posts.csv');
})->with(['local' => false, 'S3' => true]);

it('rejects a failed export file write and can execute the original serialized payload after recovery', function (string $stage, bool $hasPreviousUser, bool $throws): void {
    app()->bind(Authenticatable::class, User::class);
    Exceptions::fake();
    $disk = Storage::fake('local');
    $export = Export::create([
        'user_id' => auth()->id(),
        'exporter' => WorkerPostExporter::class,
        'file_disk' => 'local',
        'file_name' => 'posts',
        'total_rows' => 7,
        'processed_rows' => 2,
        'successful_rows' => 1,
    ]);
    $posts = collect(['First, quoted', 'Second', 'Broken', 'Fourth', 'Last'])
        ->map(static fn (string $title): Post => Post::factory()->create(['title' => $title]));
    $query = EloquentSerializeFacade::serialize(Post::query()->orderBy('id'));
    $columnMap = ['title' => 'Post title'];
    $directory = $export->getFileDirectory();
    $path = $directory . '/' . match ($stage) {
        'header' => 'headers.csv',
        'chunk' => '0000000000000003.csv',
        'xlsx' => 'posts.xlsx',
    };

    if ($stage === 'xlsx') {
        $disk->put($directory . '/headers.csv', "\xEF\xBB\xBF\"Post title\"\n");
        $disk->put($directory . '/0000000000000001.csv', "\"First, quoted\"\nSecond\nFourth\nLast\n");
    }
    $job = match ($stage) {
        'header' => (new PrepareCsvExport($export, $query, $columnMap, records: []))->withFakeBatch()[0],
        'chunk' => new ExportCsv($export, $query, $posts->pluck('id')->all(), 3, $columnMap),
        'xlsx' => new CreateXlsxFile($export, $columnMap),
    };
    $payload = serialize($job);
    $guard = auth()->guard();
    $previousUser = $hasPreviousUser ? User::factory()->create() : null;

    if ($previousUser) {
        $guard->setUser($previousUser);
    } else {
        $guard->forgetUser();
    }

    $failingDisk = Mockery::mock($disk);
    $write = $failingDisk->shouldReceive($stage === 'xlsx' ? 'putFileAs' : 'put');
    $temporaryFile = null;
    $write->andReturnUsing(function (...$arguments) use ($stage, $throws, $path, &$temporaryFile): bool {
        if ($stage === 'xlsx') {
            $temporaryFile = $arguments[1]->getPathname();
        }

        if ($throws) {
            throw UnableToWriteFile::atLocation($path);
        }

        return false;
    });
    Storage::set('local', $failingDisk);

    try {
        expect(fn () => unserialize($payload)->handle())->toThrow(UnableToWriteFile::class);
        expect($export->refresh()->processed_rows)->toBe(2)
            ->and($export->successful_rows)->toBe(1)
            ->and($disk->exists($path))->toBeFalse();

        if ($stage === 'chunk') {
            expect(auth()->guard())->toBe($guard)
                ->and($guard->user())->toBe($previousUser);
        }

        if ($temporaryFile !== null) {
            expect(file_exists($temporaryFile))->toBeFalse();
        }

        Storage::set('local', $disk);
        unserialize($payload)->handle();

        expect($export->refresh()->processed_rows)->toBe($stage === 'chunk' ? 7 : 2)
            ->and($export->successful_rows)->toBe($stage === 'chunk' ? 5 : 1)
            ->and($disk->exists($path))->toBeTrue()
            ->and($disk->getVisibility($path))->toBe('private');
        expect(auth()->guard())->toBe($guard)
            ->and($guard->user())->toBe($previousUser);

        if ($stage === 'xlsx') {
            $reader = new XlsxReader;
            $reader->open($disk->path($path));
            $rows = [];

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
            }
            $reader->close();
        } else {
            $rows = array_values(iterator_to_array(CsvReader::fromString($disk->get($path))->getRecords()));
        }
        expect($rows)->toBe(match ($stage) {
            'header' => [['Post title']],
            'chunk' => [['First, quoted'], ['Second'], ['Fourth'], ['Last']],
            'xlsx' => [['Post title'], ['First, quoted'], ['Second'], ['Fourth'], ['Last']],
        });
    } finally {
        Storage::set('local', $disk);

        if (($temporaryFile !== null) && file_exists($temporaryFile)) {
            unlink($temporaryFile);
        }
    }
})->with([
    'header' => ['header', true],
    'chunk with previous user' => ['chunk', true],
    'chunk as guest' => ['chunk', false],
    'xlsx' => ['xlsx', true],
])->with(['returns false' => false, 'throws' => true]);

it('preserves CSV cells and records in exports', function (string $format, bool $preventFormulaInjection): void {
    app()->bind(Authenticatable::class, User::class);
    $disk = Storage::fake('local');
    $values = ['quote\\",CELL_MARKER', 'trailing,slash\\', "line one\nline two", 'ordinary', "\tINERT_MARKER"];
    $posts = collect($values)->map(static fn (string $title): Post => Post::factory()->create([
        'title' => $title,
        'content' => 'NEIGHBOR_MARKER',
    ]));
    $export = Export::create([
        'user_id' => auth()->id(),
        'exporter' => WorkerPostExporter::class,
        'file_disk' => 'local',
        'file_name' => 'posts',
        'total_rows' => count($values),
    ]);
    $query = EloquentSerializeFacade::serialize(Post::query()->orderBy('id'));
    $columnMap = ['title' => 'Title', 'content' => 'Body\\",HEADER_MARKER,slash\\'];

    (new PrepareCsvExport($export, $query, $columnMap, records: []))->withFakeBatch()[0]->handle();
    ExportColumn::configureUsing(
        static fn (ExportColumn $column) => $column->preventFormulaInjection($preventFormulaInjection),
        during: fn () => (new ExportCsv($export, $query, $posts->pluck('id')->all(), 1, $columnMap))->handle(),
    );

    if ($preventFormulaInjection) {
        $values[4] = "'\tINERT_MARKER";
    }
    $expected = [array_values($columnMap), ...array_map(static fn (string $value): array => [$value, 'NEIGHBOR_MARKER'], $values)];

    if ($format === 'csv') {
        $response = app(CsvDownloader::class)($export);
        ob_start();
        $response->sendContent();
        $content = ob_get_clean();
        $reader = CsvReader::fromString($content);
        $reader->setEscape('');

        expect(str_starts_with($content, "\xEF\xBB\xBF"))->toBeTrue()
            ->and(array_values(iterator_to_array($reader->getRecords())))->toBe($expected);

        return;
    }

    (new CreateXlsxFile($export, $columnMap))->handle();

    $reader = new XlsxReader;
    $reader->open($disk->path($export->getFileDirectory() . '/posts.xlsx'));
    $rows = [];

    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
    } finally {
        $reader->close();
    }

    expect($rows)->toBe($expected);
})->with(['csv', 'xlsx'])->with([false, true]);

it('keeps rows without a value in XLSX files with one column', function (bool $hasXlsxFile): void {
    app()->bind(Authenticatable::class, User::class);
    $disk = Storage::fake('local');
    $posts = collect(['First', null, null, 'Last'])->map(static fn (?string $content): Post => Post::factory()->create(['content' => $content]));
    $export = Export::create([
        'user_id' => auth()->id(),
        'exporter' => WorkerPostExporter::class,
        'file_disk' => 'local',
        'file_name' => 'posts',
        'total_rows' => 4,
    ]);
    $query = EloquentSerializeFacade::serialize(Post::query()->orderBy('id'));

    (new PrepareCsvExport($export, $query, ['content' => 'Content'], records: []))->withFakeBatch()[0]->handle();
    (new ExportCsv($export, $query, $posts->take(3)->pluck('id')->all(), 1, ['content' => 'Content']))->handle();
    (new ExportCsv($export, $query, $posts->skip(3)->pluck('id')->all(), 2, ['content' => 'Content']))->handle();

    $path = $disk->path('posts.xlsx');

    if ($hasXlsxFile) {
        (new CreateXlsxFile($export, ['content' => 'Content']))->handle();
        $path = $disk->path($export->getFileDirectory() . '/posts.xlsx');
    } else {
        $writer = new XlsxWriter;
        $writer->openToFile($path);
        app(XlsxExportContentGenerator::class)($export, $writer);
        $writer->close();
    }

    // OpenSpout v5 options are readonly, and v4 options do not have constructor arguments.
    if (method_exists(XlsxReaderOptions::class, '__construct')) {
        $readerOptions = new XlsxReaderOptions(SHOULD_PRESERVE_EMPTY_ROWS: true);
    } else {
        $readerOptions = new XlsxReaderOptions;
        $readerOptions->SHOULD_PRESERVE_EMPTY_ROWS = true;
    }

    $reader = new XlsxReader($readerOptions);
    $reader->open($path);
    $rows = [];

    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray()[0] ?? '';
            }
        }
    } finally {
        $reader->close();
    }

    expect($rows)->toBe(['Content', 'First', '', '', 'Last']);
})->with(['created by the job' => true, 'created when it is downloaded' => false]);

it('applies `preventFormulaInjection()` to native strings and `AsStringable` attributes in export files', function (string $format, bool $preventFormulaInjection): void {
    app()->bind(Authenticatable::class, User::class);
    $disk = Storage::fake('local');
    $posts = collect(['=2+3', 'Ordinary text', '+42', '-5'])
        ->map(static fn (string $value): Post => Post::factory()->create([
            'title' => $value,
            'content' => $value,
        ]));
    $export = Export::create([
        'user_id' => auth()->id(),
        'exporter' => WorkerPostExporter::class,
        'file_disk' => 'local',
        'file_name' => 'posts',
        'total_rows' => $posts->count(),
    ]);
    $query = EloquentSerializeFacade::serialize(Post::query()->withCasts(['content' => AsStringable::class])->orderBy('id'));
    $columnMap = ['title' => 'Native string', 'content' => 'Stringable'];

    (new PrepareCsvExport($export, $query, $columnMap, records: []))->withFakeBatch()[0]->handle();
    ExportColumn::configureUsing(
        static fn (ExportColumn $column) => $column->preventFormulaInjection($preventFormulaInjection),
        during: fn () => (new ExportCsv($export, $query, $posts->pluck('id')->all(), 1, $columnMap))->handle(),
    );

    $formula = $preventFormulaInjection ? "'=2+3" : '=2+3';
    $expected = [
        ['Native string', 'Stringable'],
        [$formula, $formula],
        ['Ordinary text', 'Ordinary text'],
        ['+42', '+42'],
        ['-5', '-5'],
    ];

    if ($format === 'csv') {
        $response = app(CsvDownloader::class)($export);
        ob_start();
        $response->sendContent();
        $content = ob_get_clean();

        expect(array_values(iterator_to_array(CsvReader::fromString($content)->getRecords())))->toBe($expected);

        return;
    }

    (new CreateXlsxFile($export, $columnMap))->handle();

    $reader = new XlsxReader;
    $reader->open($disk->path($export->getFileDirectory() . '/posts.xlsx'));
    $rows = [];
    $formulaCellCount = 0;

    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                foreach ((method_exists($row, 'getCells') ? $row->getCells() : $row->cells) as $cell) {
                    if ($cell instanceof FormulaCell) {
                        $formulaCellCount++;
                    }
                }

                $rows[] = $row->toArray();
            }
        }
    } finally {
        $reader->close();
    }

    expect($formulaCellCount)->toBe($preventFormulaInjection ? 0 : 2)
        ->and($rows)->toBe($expected);
})->with(['csv', 'xlsx'])->with([false, true]);

it('prefixes values and labels that begin with a byte order mark in export files', function (string $format): void {
    app()->bind(Authenticatable::class, User::class);
    $disk = Storage::fake('local');
    // League CSV drops a byte order mark from the start of each chunk file when it
    // is written, and again when it is read back to build the XLSX, so the first
    // and second posts each open their own chunk file.
    $values = ["\u{FEFF}=1+1", "\u{FEFF}\u{FEFF}=1+1", "\u{FEFF}=1+1"];
    $posts = collect($values)->map(static fn (string $title): Post => Post::factory()->create([
        'title' => $title,
        'content' => 'NEIGHBOR_MARKER',
    ]));
    $export = Export::create([
        'user_id' => auth()->id(),
        'exporter' => WorkerPostExporter::class,
        'file_disk' => 'local',
        'file_name' => 'posts',
        'total_rows' => count($values),
    ]);
    $query = EloquentSerializeFacade::serialize(Post::query()->orderBy('id'));
    $columnMap = ['title' => "\u{FEFF}=HEADER_MARKER", 'content' => 'Body'];

    ExportColumn::configureUsing(
        static fn (ExportColumn $column) => $column->preventFormulaInjection(),
        during: function () use ($columnMap, $export, $posts, $query): void {
            (new PrepareCsvExport($export, $query, $columnMap, records: []))->withFakeBatch()[0]->handle();
            (new ExportCsv($export, $query, [$posts[0]->getKey()], 1, $columnMap))->handle();
            (new ExportCsv($export, $query, [$posts[1]->getKey(), $posts[2]->getKey()], 2, $columnMap))->handle();
        },
    );
    $expected = [
        ["'\u{FEFF}=HEADER_MARKER", 'Body'],
        ...array_map(static fn (string $value): array => ["'" . $value, 'NEIGHBOR_MARKER'], $values),
    ];

    if ($format === 'csv') {
        $response = app(CsvDownloader::class)($export);
        ob_start();
        $response->sendContent();
        $content = ob_get_clean();
        $reader = CsvReader::fromString($content);
        $reader->setEscape('');

        expect(str_starts_with($content, "\xEF\xBB\xBF'"))->toBeTrue()
            ->and(array_values(iterator_to_array($reader->getRecords())))->toBe($expected);

        return;
    }

    if ($format === 'xlsx file') {
        (new CreateXlsxFile($export, $columnMap))->handle();
        $path = $disk->path($export->getFileDirectory() . '/posts.xlsx');
    } else {
        $path = tempnam(sys_get_temp_dir(), 'filament-export-');
        $writer = new XlsxWriter;
        $writer->openToFile($path);
        app(XlsxExportContentGenerator::class)($export, $writer);
        $writer->close();
    }

    $reader = new XlsxReader;
    $reader->open($path);
    $rows = [];
    $formulaCellCount = 0;

    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                foreach ((method_exists($row, 'getCells') ? $row->getCells() : $row->cells) as $cell) {
                    if ($cell instanceof FormulaCell) {
                        $formulaCellCount++;
                    }
                }

                $rows[] = $row->toArray();
            }
        }
    } finally {
        $reader->close();

        if ($format === 'streamed xlsx') {
            unlink($path);
        }
    }

    expect($formulaCellCount)->toBe(0)
        ->and($rows)->toBe($expected);
})->with(['csv', 'xlsx file', 'streamed xlsx']);

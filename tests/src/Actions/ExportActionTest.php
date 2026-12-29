<?php

use AnourValar\EloquentSerialize\Facades\EloquentSerializeFacade;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\Exports\ContentGenerators\CsvExportContentGenerator;
use Filament\Actions\Exports\ContentGenerators\XlsxExportContentGenerator;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Jobs\CompleteExport;
use Filament\Actions\Exports\Jobs\CreateXlsxFile;
use Filament\Actions\Exports\Jobs\ExportCompletion;
use Filament\Actions\Exports\Jobs\PrepareCsvExport;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Filament\Tests\Actions\TestCase;
use Filament\Tests\Fixtures\Exports\ActionPostExporter;
use Filament\Tests\Fixtures\Exports\ExportActions;
use Filament\Tests\Fixtures\Exports\ExportTable;
use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\PostMetadata;
use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\User;
use Illuminate\Bus\ChainedBatch;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use League\Csv\Reader as CsvReader;
use Livewire\Features\SupportTesting\Testable;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    app()->instance(Authenticatable::class, auth()->user());
    Storage::fake('local');
    config()->set('queue.default', 'sync');
    ActionPostExporter::$getterCalls = [];
    ExportActions::$authorized = true;
    ExportActions::$formats = [ExportFormat::Csv];
    ExportActions::$guard = null;
    ExportActions::$maxRows = null;
    ExportActions::$queryLimit = null;
});

it('submits a real form and completes a synchronous export using the configured guard', function (array $formats): void {
    ExportActions::$formats = $formats;
    ExportActions::$guard = 'export';
    config()->set('auth.guards.export', ['driver' => 'session', 'provider' => 'users']);
    $exportUser = User::factory()->create();
    auth('export')->setUser($exportUser);
    expect(auth()->id())->not->toBe($exportUser->id);
    Post::factory()->create(['title' => 'Included', 'rating' => 3]);
    Post::factory()->create(['title' => 'Too low', 'rating' => 1]);
    Post::factory()->create(['title' => 'Too high', 'rating' => 9]);

    livewire(ExportActions::class)
        ->callAction('export', data: ['columnMap' => ['title' => ['isEnabled' => true, 'label' => 'Post title']]])
        ->assertHasNoErrors();

    $export = Export::query()->sole();
    expect($export->total_rows)->toBe(1)
        ->and((string) $export->user_id)->toBe((string) $exportUser->id)
        ->and($export->processed_rows)->toBe(1)
        ->and($export->successful_rows)->toBe(1)
        ->and($export->completed_at)->not->toBeNull()
        ->and($export->file_name)->toBe('selected-posts')
        ->and($export->file_disk)->toBe('local');
    $files = Storage::disk('local')->allFiles($export->getFileDirectory());
    expect($files)->not->toBeEmpty();
    $contents = implode('', array_map(static fn (string $file): string => str_ends_with($file, '.csv') ? Storage::disk('local')->get($file) : '', $files));
    expect($contents)->toContain('Post title', 'Included')->not->toContain('Too low', 'Too high');
    expect(ActionPostExporter::$getterCalls)->toBe(['queue', 'connection', 'batch']);

    app(NotificationMailbox::class)->flush();
    $notifications = livewire(Notifications::class)
        ->dispatch('notificationsSent')
        ->assertCount('notifications', 1)
        ->get('notifications');

    expect($notifications->first()->getBody())->toBe('Exported 1 posts');

    if (in_array(ExportFormat::Xlsx, $formats)) {
        Storage::disk('local')->assertExists($export->getFileDirectory() . '/selected-posts.xlsx');
        $reader = new Reader;
        $reader->open(Storage::disk('local')->path($export->getFileDirectory() . '/selected-posts.xlsx'));
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        expect($rows)->toBe([['Post title'], ['Included']]);
    }
})->with([
    'CSV' => [[ExportFormat::Csv]],
    'XLSX' => [[ExportFormat::Xlsx]],
    'both' => [[ExportFormat::Csv, ExportFormat::Xlsx]],
]);

it('protects developer and user-renamed export headers in CSV and both XLSX paths', function (bool $hasColumnMapping): void {
    ExportActions::$formats = [ExportFormat::Csv, ExportFormat::Xlsx];
    ExportAction::configureUsing(static fn (ExportAction $action) => $action->columnMapping($hasColumnMapping));
    ExportColumn::configureUsing(static fn (ExportColumn $column) => $column
        ->label($column->getName() === 'title' ? '=Developer' : 'Rating')
        ->preventFormulaInjection());
    Post::factory()->create(['title' => '=2+3', 'rating' => 3]);

    livewire(ExportActions::class)
        ->callAction('export', data: $hasColumnMapping ? [
            'columnMap' => ['title' => ['isEnabled' => true, 'label' => '=Renamed']],
        ] : [])
        ->assertHasNoErrors();

    $export = Export::query()->sole();
    $disk = $export->getFileDisk();
    $directory = $export->getFileDirectory();
    $expectedRows = $hasColumnMapping
        ? [["'=Renamed"], ["'=2+3"]]
        : [["'=Developer", 'Rating'], ["'=2+3", '3']];

    $csv = implode('', iterator_to_array(app(CsvExportContentGenerator::class)($export)));
    expect(array_values(iterator_to_array(CsvReader::fromString($csv)->getRecords())))->toBe($expectedRows);

    $onDemandPath = $disk->path($directory . '/on-demand.xlsx');
    $writer = app(Writer::class);
    $writer->openToFile($onDemandPath);
    app(XlsxExportContentGenerator::class)($export, $writer);
    $writer->close();

    foreach ([$disk->path($directory . '/selected-posts.xlsx'), $onDemandPath] as $path) {
        $reader = app(Reader::class);
        $reader->open($path);
        $rows = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    foreach ($row->getCells() as $cell) {
                        expect($cell)->not->toBeInstanceOf(FormulaCell::class);
                    }
                    $rows[] = $row->toArray();
                }
            }
        } finally {
            $reader->close();
        }

        expect($rows)->toBe($expectedRows);
    }
})->with([true, false]);

it('writes each header using its own opt-out or options-dependent policy', function (int $minimum, string $expectedTitle): void {
    ExportColumn::configureUsing(static fn (ExportColumn $column) => $column->preventFormulaInjection(
        $column->getName() === 'title' ? static fn (array $options): bool => $options['minimum'] < 5 : false,
    ));
    Post::factory()->create(['title' => '=2+3', 'rating' => 7]);

    livewire(ExportActions::class)
        ->callAction('export', data: [
            'minimum' => $minimum,
            'columnMap' => [
                'title' => ['isEnabled' => true, 'label' => '=Title'],
                'rating' => ['isEnabled' => true, 'label' => '=Opted out'],
            ],
        ])
        ->assertHasNoErrors();

    $csv = implode('', iterator_to_array(app(CsvExportContentGenerator::class)(Export::query()->sole())));

    expect(array_values(iterator_to_array(CsvReader::fromString($csv)->getRecords())))->toBe([
        [$expectedTitle, '=Opted out'],
        [$minimum < 5 ? "'=2+3" : '=2+3', '7'],
    ]);
})->with([
    'options enable protection' => [2, "'=Title"],
    'options disable protection' => [6, '=Title'],
]);

it('preserves job construction and serialized chain ordering and configuration', function (array $formats, array $expectedChain): void {
    Bus::fake();
    ExportActions::$formats = $formats;
    $constructed = [];

    foreach ([PrepareCsvExport::class, CreateXlsxFile::class, ExportCompletion::class] as $jobClass) {
        app()->resolving($jobClass, function (object $job) use (&$constructed): void {
            $constructed[] = $job::class;
        });
    }

    livewire(ExportActions::class)->callAction('export')->assertHasNoErrors();

    expect($constructed)->toBe([PrepareCsvExport::class, ...$expectedChain]);
    Bus::assertDispatched(ChainedBatch::class, function (ChainedBatch $batch) use ($expectedChain): bool {
        expect($batch->queue)->toBe('exports')
            ->and($batch->connection)->toBe('sync')
            ->and($batch->chainQueue)->toBe('exports')
            ->and($batch->chainConnection)->toBe('sync')
            ->and(array_map(static fn (string $job): string => unserialize($job)::class, $batch->chained))->toBe($expectedChain);
        $restored = unserialize(serialize($batch));
        $payload = (fn (): array => get_object_vars($this))->call($restored->jobs->sole());
        expect($payload['export']->relationLoaded('user'))->toBeFalse();

        return true;
    });
})->with([
    'CSV' => [[ExportFormat::Csv], [CompleteExport::class]],
    'XLSX' => [[ExportFormat::Xlsx], [CreateXlsxFile::class, CompleteExport::class]],
    'both' => [[ExportFormat::Csv, ExportFormat::Xlsx], [CompleteExport::class, CreateXlsxFile::class]],
]);

it('honors completion job bindings and legacy typed customization', function (?string $binding, bool $hasLegacyBinding = false): void {
    Bus::fake();

    if ($hasLegacyBinding) {
        app()->bind(ExportCompletion::class);
    }

    if ($binding !== null) {
        app()->bind($binding, CustomCompleteExport::class);
    }

    app()->resolving(ExportCompletion::class, static function (ExportCompletion $job): void {
        $job->tries = 7;
    });
    app()->afterResolving(ExportCompletion::class, static function (ExportCompletion $job): void {
        $job->tries += 3;
    });

    livewire(ExportActions::class)->callAction('export')->assertHasNoErrors();

    Bus::assertDispatched(ChainedBatch::class, function (ChainedBatch $batch) use ($binding): bool {
        $completion = unserialize($batch->chained[0]);

        expect($completion::class)->toBe($binding === null ? CompleteExport::class : CustomCompleteExport::class)
            ->and($completion)->toBeInstanceOf(ExportCompletion::class)
            ->and($completion->tries)->toBe(10);

        return true;
    });
})->with([
    'default' => [null],
    'legacy binding' => [ExportCompletion::class],
    'canonical binding' => [CompleteExport::class],
    'canonical binding takes precedence' => [CompleteExport::class, true],
]);

it('keeps table filters search order and both query modifiers in the preparation payload', function (): void {
    Bus::fake();
    ExportAction::configureUsing(static fn (ExportAction $action) => $action
        ->job(CustomPrepareCsvExport::class)
        ->chunkSize(static fn (): int => 37));
    ExportActions::$guard = 'export';
    config()->set('auth.guards.export', ['driver' => 'session', 'provider' => 'users']);
    auth('export')->setUser(User::factory()->create());
    $second = Post::factory()->create(['title' => 'Match B', 'rating' => 5, 'is_published' => true]);
    $first = Post::factory()->create(['title' => 'Match A', 'rating' => 6, 'is_published' => true]);
    Post::factory()->create(['title' => 'Match low', 'rating' => 3, 'is_published' => true]);
    Post::factory()->create(['title' => 'Match high', 'rating' => 9, 'is_published' => true]);
    Post::factory()->create(['title' => 'Match draft', 'rating' => 5, 'is_published' => false]);
    Post::factory()->create(['title' => 'Other', 'rating' => 5, 'is_published' => true]);

    livewire(ExportTable::class)
        ->filterTable('published')
        ->searchTable('Match')
        ->sortTable('title')
        ->callAction(TestAction::make('export')->table(), data: ['minimum' => 5])
        ->assertHasNoFormErrors();

    Bus::assertDispatched(ChainedBatch::class, function (ChainedBatch $batch) use ($first, $second): bool {
        $job = $batch->jobs->sole();
        expect($job)->toBeInstanceOf(CustomPrepareCsvExport::class);
        $payload = (fn (): array => get_object_vars($this))->call($job);
        expect(EloquentSerializeFacade::unserialize($payload['query'])->pluck('id')->map(strval(...))->all())->toBe([(string) $first->id, (string) $second->id])
            ->and($payload['options'])->toBe(['minimum' => 5.0, 'static' => 'retained'])
            ->and($payload['columnMap'])->toBe(['title' => 'Title'])
            ->and($payload['chunkSize'])->toBe(37)
            ->and($payload['records'])->toBeNull()
            ->and($batch->name)->toBe('Post export')
            ->and($batch->options)->toMatchArray(['allowFailures' => true, 'queue' => 'exports', 'connection' => 'sync']);
        $completion = unserialize($batch->chained[0]);
        expect($completion)->toBeInstanceOf(ExportCompletion::class);
        $completionPayload = (fn (): array => get_object_vars($this))->call($completion);
        expect($completionPayload['authGuard'])->toBe('export');

        return true;
    });
});

it('exports every record once in the order of the table when the records are split into chunks', function (Closure $sort, array $expectedNumbers): void {
    ExportAction::configureUsing(static fn (ExportAction $action) => $action->chunkSize(1));
    Table::configureUsing(static fn (Table $table) => $table->defaultSort($sort));

    foreach (range(1, 30) as $number) {
        Post::factory()->create(['title' => "Post {$number}", 'rating' => ($number % 3) + 3]);
    }

    livewire(ExportTable::class)
        ->callAction(TestAction::make('export')->table(), data: ['minimum' => 3])
        ->assertHasNoFormErrors();

    $export = Export::query()->sole();
    $csv = CsvReader::fromString(implode('', iterator_to_array(app(CsvExportContentGenerator::class)($export), preserve_keys: false)));
    $csv->setHeaderOffset(0);

    expect($export->successful_rows)->toBe(30)
        ->and(array_column(iterator_to_array($csv->getRecords()), 'Title'))->toBe(
            array_map(static fn (int $number): string => "Post {$number}", $expectedNumbers),
        );
})->with([
    'column with repeated values' => [
        static fn (Builder $query): Builder => $query->orderBy('rating'),
        [...range(3, 30, 3), ...range(1, 28, 3), ...range(2, 29, 3)],
    ],
    'descending primary key' => [static fn (Builder $query): Builder => $query->orderByDesc('posts.id'), range(30, 1)],
    'repeated primary key' => [static fn (Builder $query): Builder => $query->orderBy('posts.id')->orderBy('posts.id'), range(1, 30)],
    'descending mixed primary key spellings' => [static fn (Builder $query): Builder => $query->orderByDesc('id')->orderBy('posts.id'), range(30, 1)],
    'ascending mixed primary key spellings' => [static fn (Builder $query): Builder => $query->orderBy('posts.id')->orderByDesc('id'), range(1, 30)],
    'same raw expression with different bindings' => [
        static fn (Builder $query): Builder => $query
            ->orderByRaw('case when rating = ? then 0 else 1 end', [5])
            ->orderByRaw('case when rating = ? then 0 else 1 end', [4]),
        [...range(2, 29, 3), ...range(1, 28, 3), ...range(3, 30, 3)],
    ],
]);

it('exports in the order of a table column that sorts by a relationship aggregate', function (bool $isDefaultSort): void {
    if ($isDefaultSort) {
        Table::configureUsing(static fn (Table $table) => $table->defaultSort('metadata_count', 'desc'));
    }

    $postWithMetadata = Post::factory()->create(['title' => 'With metadata', 'rating' => 5]);
    PostMetadata::factory()->for($postWithMetadata)->create();
    Post::factory()->create(['title' => 'Without metadata', 'rating' => 5]);

    $livewire = livewire(ExportTable::class);

    if (! $isDefaultSort) {
        $livewire->sortTable('metadata_count', 'desc');
    }

    $livewire
        ->callAction(TestAction::make('export')->table(), data: ['minimum' => 3])
        ->assertHasNoFormErrors();

    $export = Export::query()->sole();
    $csv = CsvReader::fromString(implode('', iterator_to_array(app(CsvExportContentGenerator::class)($export), preserve_keys: false)));
    $csv->setHeaderOffset(0);

    expect($export->successful_rows)->toBe(2)
        ->and(array_column(iterator_to_array($csv->getRecords()), 'Title'))->toBe(['With metadata', 'Without metadata']);
})->with([
    'sorted by the user' => [false],
    'default sort' => [true],
]);

it('does not multiply joined export rows across chunks when no sort is configured on PostgreSQL', function (): void {
    $users = User::factory()->count(2)->create();
    ExportAction::configureUsing(static fn (ExportAction $action) => $action->chunkSize(1));
    Table::configureUsing(static fn (Table $table) => $table
        ->defaultKeySort(false)
        ->modifyQueryUsing(static fn (Builder $query): Builder => $query
            ->crossJoin('users')
            ->whereIn('users.id', $users->modelKeys())
            ->select('posts.*')));
    Post::factory()->create(['title' => 'First', 'rating' => 4]);
    Post::factory()->create(['title' => 'Second', 'rating' => 4]);

    livewire(ExportTable::class)
        ->callAction(TestAction::make('export')->table(), data: ['minimum' => 3])
        ->assertHasNoFormErrors();

    $csv = CsvReader::fromString(implode('', iterator_to_array(app(CsvExportContentGenerator::class)(Export::query()->sole()))));
    $csv->setHeaderOffset(0);

    expect(array_column(iterator_to_array($csv->getRecords()), 'Title'))->toBe(['First', 'First', 'Second', 'Second']);
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'pgsql', 'PostgreSQL-specific preparation behavior.');

it('exports each pivot record of a table with `allowDuplicates()` once', function (?string $sortColumn, ?array $selectedQuantities, array $expectedRows, bool $hasCountsColumn = false): void {
    ExportAction::configureUsing(static fn (ExportAction $action) => $action->chunkSize(2));
    ExportBulkAction::configureUsing(static fn (ExportBulkAction $action) => $action->chunkSize(2));

    $ticket = Ticket::factory()->create();
    $departments = [
        'Sales' => Department::factory()->create(['name' => 'Sales']),
        'Support' => Department::factory()->create(['name' => 'Support']),
    ];

    foreach ([1 => 'Support', 2 => 'Sales', 3 => 'Support', 4 => 'Sales', 5 => 'Support'] as $quantity => $name) {
        $ticket->departments()->attach($departments[$name], ['quantity' => $quantity]);
    }

    $livewire = livewire(TicketDepartmentsExportTable::class, ['hasCountsColumn' => $hasCountsColumn]);

    if ($sortColumn !== null) {
        $livewire->sortTable($sortColumn, 'desc');
    }

    if ($selectedQuantities !== null) {
        $livewire
            ->selectTableRecords(DB::table('department_ticket')->whereIn('quantity', $selectedQuantities)->pluck('id')->all())
            ->callAction(TestAction::make('export')->table()->bulk());
    } else {
        $livewire->callAction(TestAction::make('export')->table());
    }

    $livewire->assertHasNoFormErrors();

    $export = Export::query()->sole();
    $csv = CsvReader::fromString(implode('', iterator_to_array(app(CsvExportContentGenerator::class)($export), preserve_keys: false)));
    $csv->setHeaderOffset(0);

    expect($export->successful_rows)->toBe(count($expectedRows))
        ->and(array_map(static fn (array $record): array => [$record['Name'], (int) $record['Quantity']], array_values(iterator_to_array($csv->getRecords()))))->toBe($expectedRows)
        ->and(array_unique(array_column(iterator_to_array($csv->getRecords()), 'ID', 'Name')))->toEqual(array_map(static fn (Department $department): string => (string) $department->id, $departments));
})->with([
    'default sort' => [null, null, [['Sales', 2], ['Sales', 4], ['Support', 1], ['Support', 3], ['Support', 5]]],
    'sorted by a related column' => ['name', null, [['Support', 5], ['Support', 3], ['Support', 1], ['Sales', 4], ['Sales', 2]]],
    'sorted by a pivot column' => ['quantity', null, [['Support', 5], ['Sales', 4], ['Support', 3], ['Sales', 2], ['Support', 1]]],
    'selected records' => [null, [1, 4, 5], [['Sales', 4], ['Support', 1], ['Support', 5]]],
    'with a `counts()` column' => ['name', null, [['Support', 5], ['Support', 3], ['Support', 1], ['Sales', 4], ['Sales', 2]], true],
]);

it('exports only the individually authorized pivot records of a table with `allowDuplicates()`', function (?int $selectedRecordsChunkSize): void {
    $ticket = Ticket::factory()->create();
    $departments = [
        'Sales' => Department::factory()->create(['name' => 'Sales']),
        'Support' => Department::factory()->create(['name' => 'Support']),
    ];

    foreach ([1 => 'Support', 2 => 'Sales', 3 => 'Support', 4 => 'Sales', 5 => 'Support'] as $quantity => $name) {
        $ticket->departments()->attach($departments[$name], ['quantity' => $quantity]);
    }

    livewire(TicketDepartmentsExportTable::class, ['shouldAuthorizeIndividualRecords' => true, 'selectedRecordsChunkSize' => $selectedRecordsChunkSize])
        ->selectTableRecords(DB::table('department_ticket')->whereIn('quantity', [1, 2, 4, 5])->pluck('id')->all())
        ->callAction(TestAction::make('export')->table()->bulk())
        ->assertHasNoFormErrors();

    $export = Export::query()->sole();
    $csv = CsvReader::fromString(implode('', iterator_to_array(app(CsvExportContentGenerator::class)($export), preserve_keys: false)));
    $csv->setHeaderOffset(0);

    expect($export->total_rows)->toBe(2)
        ->and(array_map(static fn (array $record): array => [$record['Name'], (int) $record['Quantity']], array_values(iterator_to_array($csv->getRecords()))))->toBe([['Support', 1], ['Support', 5]]);
})->with([
    'all records at once' => [null],
    'chunked records' => [1],
]);

it('honors nullable queue settings and explicit connections when dispatching and notifying', function (string $defaultConnection, ?string $connection, ?string $queue, ?string $batchName, bool $expectsStartedNotification): void {
    config()->set([
        'queue.default' => $defaultConnection,
        'testing.exports.connection' => $connection,
        'testing.exports.queue' => $queue,
        'testing.exports.batch_name' => $batchName,
    ]);
    Bus::fake();

    livewire(ExportActions::class)->callAction('export')->assertHasNoErrors();

    Bus::assertDispatched(ChainedBatch::class, function (ChainedBatch $batch) use ($connection, $queue, $batchName): bool {
        expect($batch->name)->toBe($batchName ?? '')
            ->and($batch->queue)->toBe($queue)
            ->and($batch->connection)->toBe($connection)
            ->and($batch->chainQueue)->toBe($queue)
            ->and($batch->chainConnection)->toBe($connection)
            ->and($batch->options)->toBe([
                'allowFailures' => true,
                ...($queue !== null ? ['queue' => $queue] : []),
                ...($connection !== null ? ['connection' => $connection] : []),
            ]);

        return true;
    });

    app(NotificationMailbox::class)->flush();
    livewire(Notifications::class)->dispatch('notificationsSent');
    $fake = ExportAction::fake();
    livewire(ExportActions::class)->callAction('export')->assertHasNoErrors();
    $fake->assertDispatchedTimes(ActionPostExporter::class);

    app(NotificationMailbox::class)->flush();
    $notifications = livewire(Notifications::class)
        ->dispatch('notificationsSent')
        ->assertCount('notifications', $expectsStartedNotification ? 1 : 0)
        ->get('notifications');

    if ($expectsStartedNotification) {
        expect($notifications->first()->getTitle())->toBe(__('filament-actions::export.notifications.started.title'));
    }
})->with([
    'null settings with synchronous default' => ['sync', null, null, null, false],
    'null settings with asynchronous default' => ['database', null, null, null, true],
    'explicit asynchronous connection overrides synchronous default' => ['sync', 'database', 'custom-exports', 'Custom export', true],
    'explicit synchronous connection overrides asynchronous default' => ['database', 'sync', 'custom-exports', 'Custom export', false],
]);

it('keeps bulk selected IDs separate from the full export query', function (): void {
    Bus::fake();
    $posts = Post::factory()->count(3)->create(['rating' => 4]);
    livewire(ExportTable::class)
        ->selectTableRecords([$posts[1]])
        ->callAction(TestAction::make('export')->table()->bulk())
        ->assertHasNoFormErrors();

    Bus::assertDispatched(ChainedBatch::class, function (ChainedBatch $batch) use ($posts): bool {
        $payload = (fn (): array => get_object_vars($this))->call($batch->jobs->sole());
        expect(array_map(strval(...), $payload['records']))->toBe([(string) $posts[1]->id])
            ->and(EloquentSerializeFacade::unserialize($payload['query'])->count())->toBe(3);

        return true;
    });
    expect(Export::query()->sole()->total_rows)->toBe(1);
});

it('exports the selected records that no longer match the filters or search with `deselectAllRecordsWhenFiltered(false)`', function (Closure $filterTable): void {
    Table::configureUsing(static fn (Table $table): Table => $table->deselectAllRecordsWhenFiltered(false));

    $matchingPost = Post::factory()->create(['title' => 'Matching', 'rating' => 4, 'is_published' => true]);
    $hiddenPost = Post::factory()->create(['title' => 'Hidden', 'rating' => 4, 'is_published' => false]);
    Post::factory()->create(['title' => 'Not selected', 'rating' => 4, 'is_published' => true]);

    $component = livewire(ExportTable::class)
        ->selectTableRecords([$matchingPost, $hiddenPost]);

    $filterTable($component);

    $component
        ->assertCanNotSeeTableRecords([$hiddenPost])
        ->callAction(TestAction::make('export')->table()->bulk())
        ->assertHasNoFormErrors();

    $export = Export::query()->sole();
    expect($export->total_rows)->toBe(2)
        ->and($export->successful_rows)->toBe(2);

    $files = Storage::disk('local')->allFiles($export->getFileDirectory());
    $contents = implode('', array_map(static fn (string $file): string => Storage::disk('local')->get($file), $files));
    expect($contents)->toContain('Matching', 'Hidden')->not->toContain('Not selected');
})->with([
    'filter' => [static fn (Testable $component): Testable => $component->filterTable('published')],
    'search' => [static fn (Testable $component): Testable => $component->searchTable('Matching')],
]);

it('exports the selected records found by filter base queries with `deselectAllRecordsWhenFiltered(false)`', function (?bool $trashedFilterValueWhenExporting): void {
    Table::configureUsing(static fn (Table $table): Table => $table->deselectAllRecordsWhenFiltered(false));

    $hiddenPost = Post::factory()->create(['title' => 'Hidden', 'rating' => 4, 'is_published' => false]);
    $trashedPost = Post::factory()->create(['title' => 'Trashed', 'rating' => 4, 'is_published' => true]);
    $trashedPost->delete();
    Post::factory()->create(['title' => 'Not selected', 'rating' => 4, 'is_published' => true]);

    livewire(ExportTable::class)
        ->filterTable('trashed', true)
        ->selectTableRecords([$hiddenPost, $trashedPost])
        ->filterTable('trashed', $trashedFilterValueWhenExporting)
        ->filterTable('published')
        ->assertCanNotSeeTableRecords([$hiddenPost])
        ->callAction(TestAction::make('export')->table()->bulk())
        ->assertHasNoFormErrors();

    $export = Export::query()->sole();
    expect($export->total_rows)->toBe(2)
        ->and($export->successful_rows)->toBe(2);

    $files = Storage::disk('local')->allFiles($export->getFileDirectory());
    $contents = implode('', array_map(static fn (string $file): string => Storage::disk('local')->get($file), $files));
    expect($contents)->toContain('Hidden', 'Trashed')->not->toContain('Not selected');
})->with([
    'with trashed' => [true],
    'without trashed' => [null],
]);

it('only exports the selected records that are individually authorized', function (?int $selectedRecordsChunkSize): void {
    config()->set('testing.exports.selected_records_chunk_size', $selectedRecordsChunkSize);
    $authorizedPost = Post::factory()->create(['title' => 'Authorized', 'rating' => 4]);
    $unauthorizedPost = Post::factory()->create(['title' => 'Unauthorized', 'rating' => 6]);
    $otherAuthorizedPost = Post::factory()->create(['title' => 'Also permitted', 'rating' => 3]);
    Post::factory()->create(['title' => 'Not selected', 'rating' => 4]);

    livewire(IndividuallyAuthorizedExportTable::class)
        ->selectTableRecords([$authorizedPost, $unauthorizedPost, $otherAuthorizedPost])
        ->callAction(TestAction::make('export')->table()->bulk())
        ->assertHasNoFormErrors();

    $export = Export::query()->sole();
    expect($export->total_rows)->toBe(2)
        ->and($export->successful_rows)->toBe(2)
        ->and($export->completed_at)->not->toBeNull();

    $files = Storage::disk('local')->allFiles($export->getFileDirectory());
    $contents = implode('', array_map(static fn (string $file): string => Storage::disk('local')->get($file), $files));
    expect($contents)->toContain('Authorized', 'Also permitted')->not->toContain('Unauthorized', 'Not selected');
})->with([
    'all records at once' => [null],
    'chunked records' => [1],
]);

it('dispatches only the keys of the individually authorized records', function (): void {
    config()->set('queue.default', 'database');
    Bus::fake();
    $posts = Post::factory()->count(2)->sequence(['rating' => 6], ['rating' => 4])->create();

    livewire(IndividuallyAuthorizedExportTable::class)
        ->selectTableRecords($posts->all())
        ->callAction(TestAction::make('export')->table()->bulk())
        ->assertHasNoFormErrors();

    Bus::assertDispatched(ChainedBatch::class, function (ChainedBatch $batch) use ($posts): bool {
        $payload = (fn (): array => get_object_vars($this))->call($batch->jobs->sole());
        expect($payload['records'])->toBe([$posts[1]->getKey()]);

        return true;
    });

    app(NotificationMailbox::class)->flush();
    $notifications = livewire(Notifications::class)
        ->dispatch('notificationsSent')
        ->assertCount('notifications', 1)
        ->get('notifications');

    expect(collect($notifications)->sole()->getBody())->toContain('1 row will be processed');
});

it('rejects empty column selection and authorization revoked after mounting', function (): void {
    Bus::fake();
    livewire(ExportActions::class)
        ->callAction('export', data: ['columnMap' => ['title' => ['isEnabled' => false]]])
        ->assertActionHalted('export');

    $component = livewire(ExportActions::class)->mountAction('export');
    ExportActions::$authorized = false;
    $component->call('callMountedAction');

    expect(Export::query()->count())->toBe(0);
    Bus::assertNothingDispatched();
});

it('enforces `maxRows()` before creating an export and accepts the exact boundary', function (): void {
    Bus::fake();
    Post::factory()->count(2)->create(['rating' => 4]);
    ExportActions::$maxRows = 1;
    livewire(ExportActions::class)->callAction('export')->assertHasNoErrors();
    expect(Export::query()->count())->toBe(0);
    Bus::assertNothingDispatched();

    ExportActions::$maxRows = 2;
    livewire(ExportActions::class)->callAction('export')->assertHasNoErrors();
    expect(Export::query()->sole()->total_rows)->toBe(2);
    Bus::assertDispatchedTimes(ChainedBatch::class, 1);
});

it('rolls back the export and preserves its directory when file name evaluation or validation fails', function (string $source, bool $throwsDuringEvaluation): void {
    Bus::fake();
    config()->set("testing.exports.{$source}_file_name", $throwsDuringEvaluation
        ? static fn (): string => throw new RuntimeException('Cannot determine the file name.')
        : '../neighbor/posts');
    $existingPath = null;
    $event = 'eloquent.created: ' . Export::class;
    Event::listen($event, function (Export $export) use (&$existingPath): void {
        $existingPath = $export->getFileDirectory() . '/existing.txt';
        Storage::disk('local')->put($existingPath, 'Existing export');
    });

    try {
        expect(fn () => livewire(CustomFileNameExportActions::class)->callAction('export'))
            ->toThrow(
                $throwsDuringEvaluation ? RuntimeException::class : InvalidArgumentException::class,
                $throwsDuringEvaluation ? 'Cannot determine the file name.' : 'The file name must be a relative path to a file within the configured directory.',
            );
    } finally {
        Event::forget($event);
    }

    expect(Export::query()->count())->toBe(0)
        ->and(Storage::disk('local')->get($existingPath))->toBe('Existing export');
    Bus::assertNothingDispatched();
})->with(['action', 'exporter'])->with(['evaluation failure' => true, 'validation failure' => false]);

it('persists safe custom export file names using the export ID from the action or exporter', function (string $source): void {
    Bus::fake();
    config()->set("testing.exports.{$source}_file_name", static fn (Export $export): string => "nested\\posts-{$export->getKey()}");

    livewire(CustomFileNameExportActions::class)->callAction('export')->assertHasNoErrors();

    $export = Export::query()->sole();
    expect($export->file_name)->toBe("nested\\posts-{$export->getKey()}");
    Bus::assertDispatchedTimes(ChainedBatch::class, 1);
})->with(['action', 'exporter']);

class CustomPrepareCsvExport extends PrepareCsvExport {}

class CustomCompleteExport extends ExportCompletion {}

class CustomFileNameExportActions extends ExportActions
{
    public function exportAction(): ExportAction
    {
        return parent::exportAction()
            ->exporter(CustomFileNamePostExporter::class)
            ->fileName(config('testing.exports.action_file_name'));
    }
}

class IndividuallyAuthorizedExportTable extends ExportTable
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->toolbarActions([
                ExportBulkAction::make()
                    ->exporter(ActionPostExporter::class)
                    ->fileDisk('local')
                    ->formats([ExportFormat::Csv])
                    ->authorizeIndividualRecords(static fn (Post $record): bool => $record->rating < 5)
                    ->chunkSelectedRecords(config('testing.exports.selected_records_chunk_size')),
            ]);
    }
}

class CustomFileNamePostExporter extends ActionPostExporter
{
    public function getFileName(Export $export): string
    {
        return value(config('testing.exports.exporter_file_name', 'default-posts'), $export);
    }
}

class DepartmentExporter extends Exporter
{
    protected static ?string $model = Department::class;

    /**
     * @return array<ExportColumn>
     */
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label('ID'),
            ExportColumn::make('name'),
            ExportColumn::make('quantity'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        return "Exported {$export->successful_rows} departments";
    }
}

class TicketDepartmentsExportTable extends ExportActions implements HasTable
{
    use InteractsWithTable;

    public bool $hasCountsColumn = false;

    public bool $shouldAuthorizeIndividualRecords = false;

    public ?int $selectedRecordsChunkSize = null;

    public function table(Table $table): Table
    {
        return $table
            ->relationship(static fn (): BelongsToMany => Ticket::query()->sole()->departments()->withPivot('id'))
            ->inverseRelationship('tickets')
            ->allowDuplicates()
            ->columns([
                TextColumn::make('name')->sortable(),
                TextColumn::make('quantity')->sortable(),
                TextColumn::make('tickets_count')
                    ->counts('tickets')
                    ->visible(fn (): bool => $this->hasCountsColumn),
            ])
            ->headerActions([
                ExportAction::make()
                    ->exporter(DepartmentExporter::class)
                    ->columnMapping(false)
                    ->fileDisk('local')
                    ->formats([ExportFormat::Csv]),
            ])
            ->toolbarActions([
                ExportBulkAction::make()
                    ->exporter(DepartmentExporter::class)
                    ->columnMapping(false)
                    ->fileDisk('local')
                    ->formats([ExportFormat::Csv])
                    ->authorizeIndividualRecords($this->shouldAuthorizeIndividualRecords ? static fn (Department $record): bool => in_array((int) $record->quantity, [1, 3, 5], true) : null)
                    ->chunkSelectedRecords($this->selectedRecordsChunkSize),
            ]);
    }

    public function render(): string
    {
        return '<div>{{ $this->table }}<x-filament-actions::modals /></div>';
    }
}

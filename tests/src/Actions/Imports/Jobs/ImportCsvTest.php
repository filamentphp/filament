<?php

use Filament\Actions\Imports\ContentGenerators\CsvImportFailureContentGenerator;
use Filament\Actions\Imports\Events\ImportChunkProcessed;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\ImportDispatcher;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Jobs\ImportCsv;
use Filament\Actions\Imports\Models\FailedImportRow;
use Filament\Actions\Imports\Models\Import;
use Filament\Tests\Actions\TestCase;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;
use League\Csv\Reader;
use League\Csv\Writer;

uses(TestCase::class);

beforeEach(function (): void {
    app()->bind(Authenticatable::class, User::class);
    Exceptions::fake();
    $this->import = Import::create([
        'user_id' => auth()->id(),
        'file_name' => 'posts.csv',
        'file_path' => 'posts.csv',
        'importer' => AccountingPostImporter::class,
        'total_rows' => 7,
        'processed_rows' => 2,
        'successful_rows' => 2,
    ]);
});

it('accounts for mixed rows and preserves only permitted original values in the failure CSV', function (bool $serialized, bool $masked): void {
    $rows = [
        ['Headline' => 'First', 'Credential' => 'secret-first', 'Notes' => 'ordinary-first'],
        ['Headline' => '', 'Credential' => 'secret-invalid', 'Notes' => 'ordinary-invalid'],
        ['Headline' => 'Rejected', 'Credential' => 'secret-rejected', 'Notes' => 'ordinary-rejected'],
        ['Headline' => 'Broken', 'Credential' => 'secret-broken', 'Notes' => 'ordinary-broken'],
        ['Headline' => 'Last', 'Credential' => 'secret-last', 'Notes' => 'ordinary-last'],
    ];
    $columnMap = ['title' => 'Headline', 'content' => 'Credential'];
    $options = ['mask' => $masked];

    if ($serialized) {
        Bus::fake();
        // The nested importer must not serialize the loaded user either.
        $this->import->user->setAttribute('binary', "loaded-user-marker\xFF");
        app(ImportDispatcher::class)->dispatch($this->import, [$rows], $columnMap, $options, ImportCsv::class, 'web');
        $job = Bus::batched(static fn (): bool => true)->sole()->jobs->sole();
        $payload = serialize($job);
        expect($payload)->not->toContain('loaded-user-marker');
        $job = unserialize($payload);
        $restoredImport = (fn (): Import => $this->import)->call($job);
        expect($restoredImport->relationLoaded('user'))->toBeFalse();
    } else {
        $job = new ImportCsv($this->import, $rows, $columnMap, $options);
    }

    $guard = auth()->guard();
    $previousUser = User::factory()->create();
    $guard->setUser($previousUser);
    $job->handle();

    expect($this->import->refresh()->processed_rows)->toBe(7)
        ->and($this->import->successful_rows)->toBe(4)
        ->and($this->import->getFailedRowsCount())->toBe(3)
        ->and(Post::query()->orderBy('id')->get(['title', 'content', 'author_id'])->toArray())->toBe([
            ['title' => 'First', 'content' => 'secret-first', 'author_id' => (int) $this->import->user_id],
            ['title' => 'Last', 'content' => 'secret-last', 'author_id' => (int) $this->import->user_id],
        ])
        ->and(auth()->id())->toBe($previousUser->getKey())
        ->and($guard->id())->toBe($previousUser->getKey());

    $expectedData = [
        ['Headline' => '', ...($masked ? [] : ['Credential' => 'secret-invalid']), 'Notes' => 'ordinary-invalid'],
        ['Headline' => 'Rejected', ...($masked ? [] : ['Credential' => 'secret-rejected']), 'Notes' => 'ordinary-rejected'],
        ['Headline' => 'Broken', ...($masked ? [] : ['Credential' => 'secret-broken']), 'Notes' => 'ordinary-broken'],
    ];
    // JSON storage may reorder object keys, but row order and value types must be preserved.
    $sortRowKeys = static fn (array $row): array => collect($row)->sortKeys()->all();
    $failedRows = $this->import->failedRows()->orderBy('id')->get();
    expect($failedRows->pluck('data')->map($sortRowKeys)->all())->toBe(array_map($sortRowKeys, $expectedData))
        ->and($failedRows->pluck('validation_error')->all())->toBe(['The title field is required.', 'Rejected by importer.', null]);
    Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getMessage() === 'Internal failure: secret-broken');

    $csv = Writer::from(new SplTempFileObject);
    app(CsvImportFailureContentGenerator::class)($this->import, $csv);
    $reader = Reader::fromString($csv->toString());
    $reader->setHeaderOffset(0);

    expect(array_map($sortRowKeys, array_values(iterator_to_array($reader->getRecords()))))->toBe(array_map($sortRowKeys, [
        [...$expectedData[0], 'error' => 'The title field is required.'],
        [...$expectedData[1], 'error' => 'Rejected by importer.'],
        [...$expectedData[2], 'error' => 'System error, please contact support.'],
    ]));

    if ($masked) {
        expect($csv->toString())->not->toContain('Credential', 'secret-');
    }
})->with(['array rows' => false, 'dispatched and rehydrated rows' => true])->with(['ordinary' => false, 'sensitive' => true]);

it('rolls back rows and counters on a persistence exception before retrying the original serialized import', function (): void {
    $guard = auth()->guard();
    $previousUser = $guard->user();
    $payload = serialize(new ImportCsv($this->import, [
        ['title' => 'First', 'content' => 'secret-first'],
        ['title' => '', 'content' => 'secret-invalid'],
        ['title' => 'Last', 'content' => 'secret-last'],
    ], ['title' => 'title', 'content' => 'content'], ['mask' => true]));
    $event = 'eloquent.creating: ' . FailedImportRow::class;
    Event::listen($event, static fn (): never => throw new RuntimeException('Failed row storage unavailable.'));

    try {
        expect(fn () => unserialize($payload)->handle())->toThrow(RuntimeException::class, 'Failed row storage unavailable.');
        expect($this->import->refresh()->processed_rows)->toBe(2)
            ->and($this->import->successful_rows)->toBe(2)
            ->and($this->import->failedRows()->count())->toBe(0)
            ->and(Post::query()->count())->toBe(0)
            ->and(auth()->id())->toBe($previousUser->getKey())
            ->and($guard->id())->toBe($previousUser->getKey());
    } finally {
        Event::forget($event);
    }

    unserialize($payload)->handle();
    expect($this->import->refresh()->processed_rows)->toBe(5)
        ->and($this->import->successful_rows)->toBe(4)
        ->and($this->import->failedRows()->sole()->data)->toBe(['title' => ''])
        ->and(Post::query()->orderBy('id')->pluck('title')->all())->toBe(['First', 'Last']);
});

it('imports the other rows when the database rejects a row or a hook fails after the row is saved', function (string $failureType): void {
    $this->import->update(['importer' => HookedUserImporter::class, 'total_rows' => 4, 'processed_rows' => 0, 'successful_rows' => 0]);
    User::factory()->create(['email' => 'taken@example.com']);

    (new ImportCsv($this->import, [
        ['name' => 'First', 'email' => 'first@example.com'],
        ['name' => 'Duplicate', 'email' => 'taken@example.com'],
        ['name' => 'Broken', 'email' => 'broken@example.com'],
        ['name' => 'Last', 'email' => 'last@example.com'],
    ], ['name' => 'name', 'email' => 'email'], ['failureType' => $failureType]))->handle();

    expect($this->import->refresh()->processed_rows)->toBe(4)
        ->and($this->import->successful_rows)->toBe(2)
        ->and($this->import->failedRows()->orderBy('id')->pluck('data')->pluck('name')->all())->toBe(['Duplicate', 'Broken'])
        ->and(User::query()->whereIn('name', ['First', 'Duplicate', 'Broken', 'Last'])->orderBy('id')->pluck('name')->all())->toBe(['First', 'Last']);
    Exceptions::assertReported(UniqueConstraintViolationException::class);

    if ($failureType === 'runtime') {
        Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getMessage() === 'Failed after saving.');
    } else {
        expect($this->import->failedRows()->orderBy('id')->get()->last()->validation_error)->toBe('Failed after saving.');
    }
})->with(['runtime', 'row', 'validation']);

it('rolls back all rows on a `DeadlockException` and imports them once when the serialized job is retried', function (): void {
    Event::fake([ImportChunkProcessed::class]);
    config(['testing.import_deadlock' => true]);
    $this->import->update(['importer' => HookedUserImporter::class]);

    $payload = serialize(new ImportCsv($this->import, [
        ['name' => 'First', 'email' => 'first@example.com'],
        ['name' => 'Deadlock', 'email' => 'deadlock@example.com'],
        ['name' => 'Last', 'email' => 'last@example.com'],
    ], ['name' => 'name', 'email' => 'email']));

    expect(fn () => unserialize($payload)->handle())->toThrow(DeadlockException::class);

    expect($this->import->refresh()->processed_rows)->toBe(2)
        ->and($this->import->successful_rows)->toBe(2)
        ->and($this->import->failedRows()->count())->toBe(0)
        ->and(User::query()->whereIn('name', ['First', 'Deadlock', 'Last'])->count())->toBe(0);
    Event::assertNotDispatched(ImportChunkProcessed::class);

    config(['testing.import_deadlock' => false]);
    unserialize($payload)->handle();

    expect($this->import->refresh()->processed_rows)->toBe(5)
        ->and($this->import->successful_rows)->toBe(5)
        ->and($this->import->failedRows()->count())->toBe(0)
        ->and(User::query()->whereIn('name', ['First', 'Deadlock', 'Last'])->orderBy('id')->pluck('name')->all())->toBe(['First', 'Deadlock', 'Last']);
    Event::assertDispatchedTimes(ImportChunkProcessed::class, 1);
});

it('retries the whole chunk when a lost connection prevents a row savepoint from rolling back', function (): void {
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb', 'pgsql'])) {
        $this->markTestSkipped('Requires a database connection that can terminate another session.');
    }

    // A separate connection exercises a real chunk transaction without ending the test's transaction.
    $previousConnection = DB::getDefaultConnection();
    $previousUser = auth()->user();
    config([
        'database.connections.import_connection_loss' => [
            ...DB::connection()->getConfig(),
            'name' => 'import_connection_loss',
        ],
        'testing.import_control_connection' => $previousConnection,
    ]);
    Event::fake([ImportChunkProcessed::class]);
    $emails = ['connection-first@example.com', 'connection-lost@example.com', 'connection-last@example.com'];

    try {
        DB::setDefaultConnection('import_connection_loss');
        $user = User::factory()->create();
        auth()->setUser($user);
        $import = Import::create([
            'user_id' => $user->getKey(),
            'file_name' => 'users.csv',
            'file_path' => 'users.csv',
            'importer' => HookedUserImporter::class,
            'total_rows' => 3,
            'processed_rows' => 0,
            'successful_rows' => 0,
        ]);
        $payload = serialize(new ImportCsv($import, [
            ['name' => 'First', 'email' => $emails[0]],
            ['name' => 'Disconnect', 'email' => $emails[1]],
            ['name' => 'Last', 'email' => $emails[2]],
        ], ['name' => 'name', 'email' => 'email']));

        expect(fn () => unserialize($payload)->handle())->toThrow(PDOException::class);

        expect($import->refresh()->processed_rows)->toBe(0)
            ->and($import->successful_rows)->toBe(0)
            ->and($import->failedRows()->count())->toBe(0)
            ->and(User::query()->whereIn('email', $emails)->count())->toBe(0)
            ->and(auth()->id())->toBe($user->getKey());
        Event::assertNotDispatched(ImportChunkProcessed::class);

        config(['testing.import_control_connection' => null]);
        unserialize($payload)->handle();

        expect($import->refresh()->processed_rows)->toBe(3)
            ->and($import->successful_rows)->toBe(3)
            ->and($import->failedRows()->count())->toBe(0)
            ->and(User::query()->whereIn('email', $emails)->orderBy('id')->pluck('name')->all())->toBe(['First', 'Disconnect', 'Last']);
        Event::assertDispatchedTimes(ImportChunkProcessed::class, 1);
    } finally {
        try {
            if (isset($import)) {
                $import->failedRows()->delete();
                $import->delete();
            }

            if (isset($user)) {
                User::query()->whereIn('email', $emails)->orWhere('id', $user->getKey())->delete();
            }
        } finally {
            DB::setDefaultConnection($previousConnection);
            auth()->setUser($previousUser);
            DB::purge('import_connection_loss');
        }
    }
});

class AccountingPostImporter extends Importer
{
    protected static ?string $model = Post::class;

    /**
     * @return array<ImportColumn>
     */
    public static function getColumns(): array
    {
        return [
            ImportColumn::make('title')->rules(['required']),
            ImportColumn::make('content')->sensitive(static fn (array $options): bool => $options['mask']),
        ];
    }

    public function resolveRecord(): ?Post
    {
        return new Post(['author_id' => auth()->id()]);
    }

    protected function beforeValidate(): void
    {
        if ($this->data['title'] === 'Rejected') {
            throw new RowImportFailedException('Rejected by importer.');
        }

        if ($this->data['title'] === 'Broken') {
            throw new RuntimeException('Internal failure: ' . $this->data['content']);
        }
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        return '';
    }
}

class HookedUserImporter extends Importer
{
    protected static ?string $model = User::class;

    /**
     * @return array<ImportColumn>
     */
    public static function getColumns(): array
    {
        return [
            ImportColumn::make('name'),
            ImportColumn::make('email'),
        ];
    }

    public function resolveRecord(): ?User
    {
        return new User(['password' => 'password']);
    }

    protected function afterSave(): void
    {
        if ($this->data['name'] === 'Broken') {
            throw match ($this->options['failureType'] ?? 'runtime') {
                'row' => new RowImportFailedException('Failed after saving.'),
                'validation' => ValidationException::withMessages(['name' => 'Failed after saving.']),
                default => new RuntimeException('Failed after saving.'),
            };
        }

        if (($this->data['name'] === 'Deadlock') && config('testing.import_deadlock')) {
            // A synthetic PDO error does not reproduce the database's transaction rollback
            // on a real deadlock, so throw Laravel's translated exception directly.
            throw new DeadlockException('The import transaction was aborted.');
        }

        if (($this->data['name'] === 'Disconnect') && ($controlConnection = config('testing.import_control_connection'))) {
            if (DB::getDriverName() === 'pgsql') {
                $connectionId = DB::selectOne('select pg_backend_pid() as id')->id;
                expect(DB::connection($controlConnection)->selectOne('select pg_terminate_backend(?, 5000) as terminated', [$connectionId])->terminated)->toBeTrue();
            } else {
                $connectionId = DB::selectOne('select connection_id() as id')->id;
                DB::connection($controlConnection)->unprepared('KILL CONNECTION ' . (int) $connectionId);
            }

            DB::select('select 1');
        }
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        return '';
    }
}

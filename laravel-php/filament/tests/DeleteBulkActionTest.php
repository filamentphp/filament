<?php

namespace Filament\Tests\DeleteBulk;

use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Inspection;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Filters\TrashedFilter;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\LazyCollection;
use Illuminate\Testing\TestResponse;
use LogicException;
use RuntimeException;

class Project extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    public static array $deleting = [];

    protected static function booted(): void
    {
        static::deleting(static function (Project $project): void {
            static::$deleting[] = $project->id;
        });
    }
}

class ProjectPolicy
{
    public function delete(GenericUser $user, Project $project): Response
    {
        return $project->status === 'locked' ? Response::deny('Locked') : Response::allow();
    }

    public function restore(GenericUser $user, Project $project): bool
    {
        return $project->status !== 'locked';
    }

    public function forceDelete(GenericUser $user, Project $project): bool
    {
        return $project->status !== 'locked';
    }
}

class SecondaryProject extends Project
{
    protected $connection = 'secondary';

    protected $table = 'projects';
}

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    DB::statement('create table projects (id integer primary key, status varchar(20), deleted_at datetime null)');
    Gate::policy(Project::class, ProjectPolicy::class);
    Project::$deleting = [];

    foreach (range(1, 6) as $id) {
        DB::table('projects')->insert(['id' => $id, 'status' => in_array($id, [2, 5], true) ? 'locked' : 'open']);
    }
});

function registerTable(Table $table): void
{
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
}

function selectAll(array $except = [], array $filters = []): string
{
    $token = test()->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords', 'arguments' => ['selectAll' => true, 'filters' => $filters]])
        ->assertOk()->json('result.recordSelection.token');

    if ($except !== []) {
        $token = test()->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords', 'arguments' => ['selection' => $token, 'deselect' => array_map(strval(...), $except), 'filters' => $filters]])
            ->assertOk()->json('result.recordSelection.token');
    }

    return $token;
}

function runBulk(string $action, string $token, array $filters = []): TestResponse
{
    return test()->postJson('/admin/overview', [
        'component' => "table.toolbarActions.{$action}", 'method' => 'action',
        'table' => ['component' => 'table', 'selection' => $token, 'filters' => (object) $filters],
    ]);
}

it('deletes every selected record it may, skipping excluded and denied records', function (string $locale): void {
    $fixture = json_decode(file_get_contents(__DIR__ . '/../../../conformance/delete-bulk-action.json'), true, flags: JSON_THROW_ON_ERROR);
    app()->setLocale($locale);
    registerTable(Table::make()->query(Project::query())->columns([TextColumn::make('status')])->toolbarActions([DeleteBulkAction::make()]));

    foreach ($fixture['cases'] as $case) {
        DB::table('projects')->update(['deleted_at' => null]);
        $token = isset($case['select'])
            ? test()->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords', 'arguments' => ['select' => array_map(strval(...), $case['select'])]])->assertOk()->json('result.recordSelection.token')
            : selectAll(except: $case['except']);

        runBulk('delete', $token)
            ->assertOk()
            ->assertJsonPath('result.bulkResults', $case['results'])
            ->assertJsonPath('result.message', $case['messages'][$locale]);

        expect(Project::orderBy('id')->pluck('id')->all())->toBe($case['remaining']);
    }

    expect(Project::$deleting)->toBe([1, 4, 6]);

    if ($locale === 'en') {
        $action = collect(test()->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords', 'arguments' => (object) []])->assertOk()->json('result.layoutSlots.0.schema'))->firstWhere('key', 'table.toolbarActions.delete');

        expect($action['props'])->toMatchArray(['label' => $fixture['label'], 'color' => $fixture['color'], 'successNotificationTitle' => $fixture['notification']])
            ->and($action['surfaces']['modal']['props'])->toMatchArray(['heading' => $fixture['heading'], 'submitActionLabel' => $fixture['submit']]);
    }
})->with(['en', 'ar']);

it('runs a registered delete with its hooks unless the bulk action writes on its own', function (bool $own, string $key): void {
    $calls = [];
    $projects = Resource::make(Project::class)
        ->actions([DeleteAction::make()->before(static function (Project $record) use (&$calls): void {
            $calls[] = "registered:{$record->id}";
        })]);
    $bulk = DeleteBulkAction::make($key);

    if ($own) {
        $bulk->using(static function (Project $record) use (&$calls): bool {
            $calls[] = "own:{$record->id}";

            return (bool) $record->delete();
        });
    }

    $projects->table(Table::make()->columns([TextColumn::make('status')])->toolbarActions([$bulk]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();
    $token = test()->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['select' => ['1', '2', '3']]])
        ->assertOk()->json('result.recordSelection.token');

    test()->postJson('/admin/overview', [
        'component' => "projects.toolbarActions.{$key}", 'method' => 'action',
        'table' => ['component' => 'projects', 'selection' => $token, 'filters' => (object) []],
    ])->assertOk()->assertJsonPath('result.bulkResults.*.status', ['completed', 'rejected', 'completed']);

    expect($calls)->toBe($own ? ['own:1', 'own:3'] : ['registered:1', 'registered:3'])
        ->and(Project::onlyTrashed()->orderBy('id')->pluck('id')->all())->toBe([1, 3]);
})->with([
    'registered' => [false, 'delete'],
    'registered, renamed' => [false, 'deleteSelected'],
    'own' => [true, 'delete'],
]);

it('restores and force deletes only deleted records, shown by the trashed filter', function (): void {
    Project::whereKey([1, 2, 3])->delete();
    registerTable(Table::make()->query(Project::query())->columns([TextColumn::make('status')])->filters([TrashedFilter::make()])
        ->toolbarActions([DeleteBulkAction::make(), RestoreBulkAction::make(), ForceDeleteBulkAction::make()]));

    $visible = fn (array $filters): array => array_values(array_map(
        static fn (array $node): string => str_replace('table.toolbarActions.', '', $node['key']),
        array_filter(
            test()->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords', 'arguments' => ['filters' => $filters]])->assertOk()->json('result.layoutSlots.0.schema') ?? [],
            static fn (array $node): bool => ! ($node['hidden'] ?? false),
        ),
    ));

    expect($visible([]))->toBe(['delete'])
        ->and($visible(['trashed' => ['value' => '1']]))->toBe(['delete', 'restore', 'forceDelete'])
        ->and($visible(['trashed' => ['value' => '0']]))->toBe(['restore', 'forceDelete']);

    $filters = ['trashed' => ['value' => '1']];
    runBulk('restore', selectAll(except: [6], filters: $filters), $filters)
        ->assertOk()
        ->assertJsonPath('result.bulkResults.*.status', ['completed', 'rejected', 'completed', 'rejected', 'rejected'])
        ->assertJsonPath('result.message', "Restored 2 of 5. You don't have permission to restore 1. 2 could not be restored.");

    Project::whereKey([1, 4])->delete();
    runBulk('forceDelete', selectAll(filters: ['trashed' => ['value' => '0']]), ['trashed' => ['value' => '0']])
        ->assertOk()
        ->assertJsonPath('result.bulkResults.*.status', ['completed', 'rejected', 'completed'])
        ->assertJsonPath('result.message', "Deleted 2 of 3. You don't have permission to delete 1.");

    expect(Project::withTrashed()->orderBy('id')->pluck('id')->all())->toBe([2, 3, 5, 6]);
});

it('stops only when an outcome is unknown', function (): void {
    registerTable(Table::make()->query(Project::query())->columns([TextColumn::make('status')])->toolbarActions([
        DeleteBulkAction::make()->using(static function (Project $record): bool {
            if ($record->id === 4) {
                throw new RuntimeException('Lost the response.');
            }

            return $record->id === 1 ? false : (bool) $record->delete();
        }),
    ]));

    runBulk('delete', selectAll())
        ->assertOk()
        ->assertJsonPath('result.bulkResults.*.status', ['failed', 'rejected', 'completed', 'unknown', 'unattempted', 'unattempted'])
        ->assertJsonMissingPath('result.message');

    expect(Project::onlyTrashed()->pluck('id')->all())->toBe([3]);
});

it('marks a record whose delete fails as failed and continues in debug mode', function (): void {
    config(['app.debug' => true]);
    Exceptions::fake();
    registerTable(Table::make()->query(Project::query())->columns([TextColumn::make('status')])->toolbarActions([
        DeleteBulkAction::make()->using(static fn (Project $record): bool => $record->id === 1 ? DB::statement('delete from missing_projects') : (bool) $record->delete()),
    ]));

    runBulk('delete', selectAll())->assertOk()->assertJsonPath('result.bulkResults.0.status', 'failed')->assertJsonPath('result.bulkResults.2.status', 'completed');

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(QueryException::class);
});

it('requires a reason to write the selection with one query', function (): void {
    expect(fn () => DeleteBulkAction::make()->fetchSelectedRecords(false))->toThrow(LogicException::class);

    registerTable(Table::make()->query(Project::query())->columns([TextColumn::make('status')])->toolbarActions([
        DeleteBulkAction::make()->fetchSelectedRecords(false, reason: 'Projects have no observers and any editor may delete them.')->chunkSelectedRecords(2),
    ]));
    $token = selectAll(except: [3]);
    Project::whereKey(6)->forceDelete();

    runBulk('delete', $token)
        ->assertOk()
        ->assertJsonPath('result.bulkResults.*.status', ['completed', 'completed', 'completed', 'completed', 'rejected']);

    expect(Project::orderBy('id')->pluck('id')->all())->toBe([3])
        ->and(Project::withTrashed()->orderBy('id')->pluck('id')->all())->toBe([1, 2, 3, 4, 5])
        ->and(Project::$deleting)->toBe([]);
});

it('rolls back an incomplete fast write on the model connection', function (): void {
    config()->set('database.connections.secondary', ['driver' => 'sqlite', 'database' => ':memory:']);
    $connection = DB::connection('secondary');
    $connection->statement('create table projects (id integer primary key, status varchar(20), deleted_at datetime null)');
    $connection->table('projects')->insert([
        ['id' => 1, 'status' => 'open'],
        ['id' => 2, 'status' => 'open'],
    ]);
    $connection->statement('create trigger skip_second before update of deleted_at on projects when old.id = 2 begin select raise(ignore); end');
    Gate::policy(SecondaryProject::class, ProjectPolicy::class);
    registerTable(Table::make()->query(SecondaryProject::query())->columns([TextColumn::make('status')])->toolbarActions([
        DeleteBulkAction::make()->fetchSelectedRecords(false, reason: 'Projects have no observers and all users may delete them.'),
    ]));

    runBulk('delete', selectAll())->assertOk()->assertJsonPath('result.bulkResults.*.status', ['failed', 'failed']);

    expect(SecondaryProject::orderBy('id')->pluck('id')->all())->toBe([1, 2]);
});

it('restores and permanently deletes with the fast path', function (): void {
    $reason = 'Projects have no observers and all users may write them.';
    registerTable(Table::make()->query(Project::query())->columns([TextColumn::make('status')])->filters([TrashedFilter::make()])->toolbarActions([
        RestoreBulkAction::make()->fetchSelectedRecords(false, reason: $reason),
        ForceDeleteBulkAction::make()->fetchSelectedRecords(false, reason: $reason),
    ]));
    Project::whereKey([1, 2])->delete();
    $filters = ['trashed' => ['value' => '0']];

    runBulk('restore', selectAll(filters: $filters), $filters)->assertOk()->assertJsonPath('result.bulkResults.*.status', ['completed', 'completed']);

    expect(Project::orderBy('id')->pluck('id')->all())->toBe([1, 2, 3, 4, 5, 6]);

    Project::whereKey([1, 2])->delete();
    runBulk('forceDelete', selectAll(filters: $filters), $filters)->assertOk()->assertJsonPath('result.bulkResults.*.status', ['completed', 'completed']);

    expect(Project::withTrashed()->orderBy('id')->pluck('id')->all())->toBe([3, 4, 5, 6]);
});

it('passes only records the user may delete to its own `action()`, in chunks', function (): void {
    $calls = [];
    registerTable(Table::make()->query(Project::query())->columns([TextColumn::make('status')])->toolbarActions([
        DeleteBulkAction::make()->chunkSelectedRecords(2)->action(static function (LazyCollection $records) use (&$calls): void {
            foreach ($records as $record) {
                $calls[] = $record->id;
            }
        }),
    ]));

    runBulk('delete', selectAll())
        ->assertOk()
        ->assertJsonPath('result.bulkResults.*.status', ['completed', 'rejected', 'completed', 'completed', 'rejected', 'completed']);

    expect($calls)->toBe([1, 3, 4, 6]);
});

it('reports only records its lazy `action()` reads as completed', function (bool $readFirst): void {
    $calls = [];
    registerTable(Table::make()->query(Project::query())->columns([TextColumn::make('status')])->toolbarActions([
        DeleteBulkAction::make()->chunkSelectedRecords(2)
            ->authorizeIndividualRecords(static fn (Project $record): bool => $record->id !== 1)
            ->action(static function (LazyCollection $records) use ($readFirst, &$calls): void {
                if (! $readFirst) {
                    return;
                }

                foreach ($records as $record) {
                    $calls[] = $record->id;

                    break;
                }
            }),
    ]));

    runBulk('delete', selectAll(except: [5, 6]))->assertOk()->assertJsonPath('result.bulkResults.*.status', [
        'rejected', $readFirst ? 'completed' : 'unattempted', 'unattempted', 'unattempted',
    ]);

    expect($calls)->toBe($readFirst ? [2] : []);
})->with([false, true]);

it('customizes the failure title with the counts', function (): void {
    registerTable(Table::make()->query(Project::query())->columns([TextColumn::make('status')])->toolbarActions([
        DeleteBulkAction::make()
            ->authorizeIndividualRecords(static fn (Project $record): bool => $record->id !== 1)
            ->failureNotificationTitle(static fn (int $successCount, int $totalCount): string => "{$successCount} of {$totalCount} projects deleted."),
    ]));

    runBulk('delete', selectAll())
        ->assertOk()
        ->assertJsonPath('result.message', "5 of 6 projects deleted. You don't have permission to delete 1.");

    expect(Project::onlyTrashed()->count())->toBe(5);
});

it('skips a record restored and deleted again since it was selected', function (): void {
    Project::whereKey([1, 3])->delete();
    $projects = Resource::make(Project::class)
        ->generationUsing(static fn (Project $record): string => (string) $record->deleted_at)
        ->table(Table::make()->columns([TextColumn::make('status')])->filters([TrashedFilter::make()])->toolbarActions([ForceDeleteBulkAction::make()]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();
    $filters = ['trashed' => ['value' => '0']];
    $token = test()->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['selectAll' => true, 'filters' => $filters]])
        ->assertOk()->json('result.recordSelection.token');
    // Restoring and deleting project 1 again gives it a new generation.
    DB::table('projects')->where('id', 1)->update(['deleted_at' => '2020-01-01 00:00:00']);

    test()->postJson('/admin/overview', [
        'component' => 'projects.toolbarActions.forceDelete', 'method' => 'action',
        'table' => ['component' => 'projects', 'selection' => $token, 'filters' => $filters],
    ])->assertOk()->assertJsonPath('result.bulkResults.*.status', ['rejected', 'completed']);

    expect(Project::onlyTrashed()->pluck('id')->all())->toBe([1]);
});

it('reports writing the selection with one query in panel inspection', function (): void {
    $projects = Resource::make(Project::class)->actions([DeleteAction::make()])->table(Table::make()->columns([TextColumn::make('status')])->toolbarActions([
        DeleteBulkAction::make()->fetchSelectedRecords(false, reason: 'Projects have no observers.'),
    ]));
    $panel = Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])]);
    $panel->register();

    expect($panel->inspect()->toArray()['resources']['projects']['actions']['delete']['ui']['handler'])
        ->toBe(Inspection::unknown('`fetchSelectedRecords(false)` writes the selection with one query, without per-record checks or model events: Projects have no observers.'));
});

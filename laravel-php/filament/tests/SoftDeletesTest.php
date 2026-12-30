<?php

namespace Filament\Tests\SoftDeletes;

use Filament\Actions\Action;
use Filament\Actions\ActionFailed;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\Testing\TestAction;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\TrashedFilter;
use Filament\Resources\Pages\Page;
use Filament\Resources\Pages\RecordPage;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

use function Filament\Testing\page;

class Project extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}

class ProjectResource extends Resource
{
    public function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()->withoutGlobalScope(SoftDeletingScope::class);
    }
}

class ArchivedProjectResource extends ProjectResource
{
    public function getRecordRouteBindingEloquentQuery(): Builder
    {
        return Project::on('archive')->withTrashed();
    }
}

class DeletedProjectResource extends Resource
{
    public function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->onlyTrashed();
    }
}

class RenameProject
{
    public function __invoke(Project $record): void
    {
        $record->slug = 'renamed';
        $record->save();
    }
}

class ProjectPolicy
{
    public function delete(GenericUser $user, Project $project): bool
    {
        return $user->denied !== 'delete';
    }

    public function restore(GenericUser $user, Project $project): bool
    {
        return $user->denied !== 'restore';
    }

    public function forceDelete(GenericUser $user, Project $project): bool
    {
        return $user->denied !== 'forceDelete';
    }
}

beforeEach(function (): void {
    $this->actingAs($this->user = new GenericUser(['id' => 1, 'denied' => null]));
    Gate::policy(Project::class, ProjectPolicy::class);
    DB::statement('create table projects (id integer primary key, slug text, parent_id integer, deleted_at datetime)');
    $this->project = Project::forceCreate(['slug' => 'atlas']);
    $this->projects = ProjectResource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('slug', '!=', 'hidden'))
        ->attributes([Attribute::make('slug')->searchable(), Attribute::make('parent.slug')])
        ->relationships(['parent'])
        ->api()
        ->actions([DeleteAction::make(), RestoreAction::make(), ForceDeleteAction::make()]);
    $this->projects->table(Table::make()
        ->columns([TextColumn::make('slug'), TextColumn::make('parent.slug')])
        ->filters([TrashedFilter::make()])
        ->recordActions([
            $this->projects->getAction('delete'),
            $this->projects->getAction('restore'),
            $this->projects->getAction('forceDelete'),
        ]));
    $this->projects->pages([
        'view' => ViewRecord::route('/{record}')->headerActions([
            $this->projects->getAction('delete'),
            $this->projects->getAction('restore'),
            $this->projects->getAction('forceDelete'),
        ]),
    ]);
    Panel::make('app')->resources([$this->projects])->pages([
        \Filament\Page::make('overview')->content([$this->projects->getTable()]),
    ])->register();
});

it('translates deleted record filters, confirmations and feedback in the request locale', function (): void {
    $this->project->delete();
    app()->setLocale('ar');
    $this->postJson('/app/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['filters' => ['trashed' => ['value' => '0']]],
    ])->assertOk()
        ->assertJsonPath('result.filterForms.trashed.0.props.label', 'السجلات المحذوفة')
        ->assertJsonPath('result.filterForms.trashed.0.props.placeholder', 'بدون السجلات المحذوفة')
        ->assertJsonPath('result.filterForms.trashed.0.props.options.0.label', 'مع السجلات المحذوفة')
        ->assertJsonPath('result.filterIndicators.0.label', 'السجلات المحذوفة فقط');

    $this->get('/app/projects/atlas', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.headerActions.1.props.label', 'استعادة')
        ->assertJsonPath('props.page.headerActions.1.props.successNotificationTitle', 'تمت الاستعادة')
        ->assertJsonPath('props.page.headerActions.1.surfaces.modal.props.heading', 'استعادة project')
        ->assertJsonPath('props.page.headerActions.1.surfaces.modal.props.submitActionLabel', 'استعادة')
        ->assertJsonPath('props.page.headerActions.2.props.label', 'حذف نهائي')
        ->assertJsonPath('props.page.headerActions.2.props.successNotificationTitle', 'تم الحذف')
        ->assertJsonPath('props.page.headerActions.2.surfaces.modal.props.heading', 'حذف نهائي لـ project')
        ->assertJsonPath('props.page.headerActions.2.surfaces.modal.props.submitActionLabel', 'حذف');
});

it('only opens deleted rows when the resource allows deleted route bindings', function (): void {
    $this->project->delete();
    $projects = Resource::make(Project::class)->pages(['view' => ViewRecord::route('/{record}')])
        ->table(Table::make()->columns([TextColumn::make('slug')])->filters([TrashedFilter::make()]));
    Panel::make('staff')->resources([$projects])->pages([\Filament\Page::make('overview')->content([$projects->getTable()])])->register();
    $arguments = ['filters' => ['trashed' => ['value' => '0']]];
    $read = ['component' => 'projects', 'method' => 'getRecords', 'arguments' => $arguments];
    $open = ['component' => 'projects', 'method' => 'openRecord', 'arguments' => $arguments + ['key' => '1']];

    $this->postJson('/app/overview', $read)->assertOk()->assertJsonPath('result.records.0.hasRecordUrl', true);
    $this->postJson('/app/overview', $open)->assertOk()->assertJsonPath('result', url('/app/projects/atlas'));
    $this->postJson('/staff/overview', $read)->assertOk()->assertJsonPath('result.records.0.key', '1')->assertJsonMissingPath('result.records.0.hasRecordUrl');
    $this->postJson('/staff/overview', $open)->assertNotFound();
});

it('rechecks the action policy and the current filter before changing a row', function (string $action, string $label): void {
    $filters = [];

    if ($action !== 'delete') {
        $this->project->delete();
        $filters = ['trashed' => ['value' => '0']];
    }

    $actions = $this->postJson('/app/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['filters' => $filters],
    ])->assertOk()->json('result.records.0.recordActions');
    $request = [
        'component' => collect($actions)->firstWhere('props.label', $label)['key'], 'method' => 'action',
        'table' => ['component' => 'projects', 'key' => '1', 'filters' => $filters],
    ];

    if ($action !== 'delete') {
        $this->postJson('/app/overview', [...$request, 'table' => ['component' => 'projects', 'key' => '1']])->assertNotFound();
    }

    $this->user->denied = $action;
    $this->postJson('/app/overview', $request)->assertNotFound();
    expect(Project::withTrashed()->sole()->trashed())->toBe($action !== 'delete');

    $this->user->denied = null;
    $this->postJson('/app/overview', $request)->assertOk();
    expect(Project::withTrashed()->first()?->trashed())->toBe(match ($action) {
        'delete' => true, 'restore' => false, 'forceDelete' => null,
    });
})->with([['delete', 'Delete'], ['restore', 'Restore'], ['forceDelete', 'Force delete']]);

it('keeps deleted records out of search results and related columns', function (): void {
    Project::forceCreate(['slug' => 'child', 'parent_id' => 1]);
    $search = fn () => $this->get('/api/app/projects?searchTerm=atlas')->assertOk();
    $table = fn () => $this->postJson('/app/overview', ['component' => 'projects', 'method' => 'getRecords'])->assertOk();
    $search()->assertJsonPath('meta.total', 1);
    $table()->assertJsonPath('result.records.1.cells.1.props.state', 'atlas');

    $this->project->delete();
    $search()->assertJsonPath('meta.total', 0);
    $table()->assertJsonPath('result.total', 1)->assertJsonPath('result.records.0.cells.0.props.state', 'child')->assertDontSee('atlas');
});

it('restores or permanently deletes a trashed route without widening ordinary reads', function (): void {
    $page = fn (): array => $this->get('/app/projects/atlas?tab=details', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $url = $page()['methodsUrl'];
    $run = fn (string $name) => $this->postJson($url, ['component' => 'headerActions.' . $name, 'method' => 'action']);
    $labels = static fn (): array => array_values(array_filter(data_get($page(), 'headerActions.*.props.label')));
    expect($labels())->toBe(['Delete']);
    $run('forceDelete')->assertNotFound();
    $run('restore')->assertNotFound();
    $run('delete')->assertOk();
    expect($this->projects->find(1))->toBeNull()
        ->and(Resource::make(Project::class)->resolveRecordRouteBinding('atlas'))->toBeNull()
        ->and(Resource::make(Project::class)->resolveRecordRouteBinding('atlas', static fn (Builder $query) => $query->withTrashed())->is($this->project))->toBeTrue()
        ->and($labels())->toBe(['Restore', 'Force delete'])
        ->and($page()['headerActions'][1]['props']['successRedirectUrl'])->toBe(url('/app/projects/atlas?tab=details'));
    $run('delete')->assertNotFound();
    $run('restore')->assertOk();
    expect(Project::sole()->slug)->toBe('atlas');

    $this->project->delete();
    $run('forceDelete')->assertOk();
    expect(Project::withTrashed()->count())->toBe(0);
});

it('keeps deleted records off custom record pages', function (): void {
    Panel::make('staff')->resources([ProjectResource::make(Project::class)->pages(['statement' => RecordPage::route('/{record}/statement')])])->register();
    $this->get('/staff/projects/atlas/statement', ['X-Inertia' => 'true'])->assertOk();
    $this->project->delete();

    $this->get('/app/projects/atlas', ['X-Inertia' => 'true'])->assertOk();
    $this->get('/staff/projects/atlas/statement', ['X-Inertia' => 'true'])->assertNotFound();
});

it('keeps a custom retryable action within an explicit `onlyTrashed()` resource query', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    $this->project->delete();
    $projects = DeletedProjectResource::make(Project::class)->actions([
        Action::make('rename')->retryable()->authorizeResultUsing(static fn (?Project $record): bool => $record !== null)->action(RenameProject::class),
    ]);

    expect($projects->getAction('rename')->attempt(1, [], fake()->uuid())->outcome)->toBe('success')
        ->and(Project::onlyTrashed()->sole()->slug)->toBe('renamed');
});

it('refuses a retryable force delete for the same key on another route connection', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    config(['database.connections.archive' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::connection('archive')->statement('create table projects (id integer primary key, slug text, deleted_at datetime)');
    Project::on('archive')->insert(['id' => 1, 'slug' => 'archived', 'deleted_at' => now()]);
    $this->project->delete();
    $projects = ArchivedProjectResource::make(Project::class)->actions([
        ForceDeleteAction::make()->retryable()->authorizeResultUsing(static fn (): bool => true),
    ]);
    $projects->pages(['view' => Page::route('/{record}')->headerActions([$projects->getAction('forceDelete')])]);
    Panel::make('staff')->resources([$projects])->register();
    $url = $this->get('/staff/projects/archived', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, [
        'component' => 'headerActions.forceDelete', 'method' => 'action', 'arguments' => ['requestId' => fake()->uuid()],
    ])->assertNotFound();
    $this->assertDatabaseCount('filament_action_receipts', 0);
    expect(Project::onlyTrashed()->sole()->slug)->toBe('atlas')
        ->and(Project::on('archive')->onlyTrashed()->sole()->slug)->toBe('archived');
});

it('recovers the outcome after the page or row stops offering the action', function (string $name, bool $row): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();

    if ($name === 'restore') {
        $this->project->delete();
    }

    $authorized = true;
    $action = $name === 'restore' ? RestoreAction::make() : DeleteAction::make();
    $projects = ProjectResource::make(Project::class)->actions([
        $action->retryable()->authorizeResultUsing(static function () use (&$authorized): bool {
            return $authorized;
        })->resultDataUsing(static fn (): array => ['slug' => 'atlas']),
    ]);
    $projects->pages(['view' => Page::route('/{record}')->headerActions([$projects->getAction($name)])]);
    $projects->table(Table::make()->columns([TextColumn::make('slug')])->filters([TrashedFilter::make()])->recordActions([$projects->getAction($name)]));
    Panel::make('staff')->resources([$projects])->pages([\Filament\Page::make('overview')->content([$projects->getTable()])])->register();
    $url = $row ? '/staff/overview' : $this->get('/staff/projects/atlas', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $request = [
        'component' => ($row ? 'projects.recordActions-31.' : 'headerActions.') . $name,
        'method' => 'actionResult', 'arguments' => ['requestId' => fake()->uuid()],
    ];

    if ($row) {
        $request['table'] = ['component' => 'projects', 'key' => '1', 'filters' => ['trashed' => ['value' => '1']]];
    }

    $this->postJson($url, [...$request, 'method' => 'action'])->assertOk();
    $this->postJson($url, $request)->assertOk()->assertJsonPath('result.outcome', 'success')->assertJsonPath('result.data', []);
    $authorized = false;
    $this->postJson($url, $request)->assertForbidden();
})->with(['delete', 'restore'])->with([false, true]);

it('rechecks each policy independently after the page opens', function (string $action): void {
    if ($action !== 'delete') {
        $this->project->delete();
    }

    $page = $this->get('/app/projects/atlas', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $this->user->denied = $action;
    $this->postJson($page['methodsUrl'], ['component' => 'headerActions.' . $action, 'method' => 'action'])->assertNotFound();
    expect(fn () => $this->projects->getAction($action)->run(1))->toThrow(AuthorizationException::class)
        ->and(Project::withTrashed()->sole()->trashed())->toBe($action !== 'delete');
})->with(['delete', 'restore', 'forceDelete']);

it('rechecks the trashed filter and restored record generation before reordering', function (): void {
    DB::statement('alter table projects add generation integer default 0');
    DB::statement('alter table projects add position integer default 1');
    Project::restoring(static function (Project $project): void {
        $project->generation++;
    });
    $other = Project::forceCreate(['slug' => 'other', 'position' => 2]);
    $projects = Resource::make(Project::class)
        ->generationUsing(static fn (Project $record): int => $record->generation)
        ->table(Table::make()->columns([TextColumn::make('slug')])->reorderable('position')->filters([TrashedFilter::make()]));
    Panel::make('staff')->resources([$projects])->pages([\Filament\Page::make('overview')->content([$projects->getTable()])])->register();
    $url = '/staff/overview';
    $read = ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['reordering' => true]];
    $token = $this->postJson($url, $read)->assertOk()->json('result.reorderToken');
    $save = ['component' => 'projects', 'method' => 'reorderTable', 'arguments' => ['reordering' => true, 'movedKey' => '2', 'toIndex' => 0, 'reorderToken' => $token]];
    $other->delete();
    $this->postJson($url, $read)->assertOk()->assertJsonPath('result.records.*.key', ['1']);
    $this->postJson($url, $save)->assertConflict();
    $other->restore();
    $this->postJson($url, $save)->assertConflict();
    $other->delete();
    $read['arguments']['filters'] = ['trashed' => ['value' => '1']];
    $token = $this->postJson($url, $read)->assertOk()->assertJsonPath('result.records.*.key', ['1', '2'])->json('result.reorderToken');
    $save['arguments'] = $read['arguments'] + ['movedKey' => '2', 'toIndex' => 0, 'reorderToken' => $token];
    $this->postJson($url, $save)->assertOk();
    expect(Project::onlyTrashed()->sole()->position)->toBe(1)->and($this->project->fresh()->position)->toBe(2);
});

it('rechecks the generation and filters of a saved table selection before deleting', function (): void {
    DB::statement('alter table projects add generation integer default 0');
    Project::restoring(static function (Project $project): void {
        $project->generation++;
    });
    $projects = Resource::make(Project::class)
        ->generationUsing(static fn (Project $record): int => $record->generation)
        ->actions([DeleteAction::make()])
        ->table(Table::make()->columns([TextColumn::make('slug')])->toolbarActions([BulkAction::make('delete')])->filters([
            TrashedFilter::make(),
            Filter::make('newest')->baseQuery(static fn (Builder $query) => $query->whereKey((clone $query)->max('id'))),
        ]));
    Panel::make('staff')->resources([$projects])->pages([\Filament\Page::make('overview')->content([$projects->getTable()])])->register();
    $delete = TestAction::make('delete')->table()->bulk();
    $page = page($this, '/staff/overview')
        ->filterTable('trashed', ['value' => '1'])
        ->filterTable('newest')
        ->selectTableRecords([$this->project]);
    $this->project->delete();
    $this->project->restore();
    $page->callAction($delete)->assertActionOutcome('failure')->response->assertJsonPath('result.bulkResults.0.status', 'rejected');
    expect(Project::count())->toBe(1);

    $page->selectTableRecords([$this->project]);
    $newer = Project::forceCreate(['slug' => 'newer']);
    $newer->delete();
    $page->callAction($delete)->assertActionOutcome('failure')->response->assertJsonPath('result.bulkResults.0.status', 'rejected');

    $newer->forceDelete();
    $page->filterTable('newest')->selectTableRecords([$this->project])
        ->callAction($delete)->assertActionOutcome('success')->response->assertJsonPath('result.bulkResults.0.status', 'completed');
    expect(Project::count())->toBe(0);
});

it('keeps the resource scope and rolls back a refused replacement', function (): void {
    $this->project->delete();
    $hidden = Project::forceCreate(['slug' => 'hidden']);
    $hidden->delete();
    $restore = $this->projects->getAction('restore')->using(static function (Project $record): bool {
        $record->restore();

        return false;
    });
    expect($this->projects->resolveRecordRouteBinding('hidden'))->toBeNull()
        ->and(fn () => $restore->run($hidden->id))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $restore->run(1))->toThrow(ActionFailed::class)
        ->and(Project::onlyTrashed()->count())->toBe(2);
});

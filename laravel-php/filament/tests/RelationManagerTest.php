<?php

namespace RelationManagers;

use Filament\Actions\Action;
use Filament\Actions\ActionFailed;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Attribute as AttributeDefinition;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Panel;
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListTab;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Method;
use Filament\Tables\Columns\Summarizers\Count;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

class Project extends Model
{
    public $timestamps = false;

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function links(): BelongsToMany
    {
        return $this->belongsToMany(Task::class, 'links');
    }

    public function assignments(): BelongsToMany
    {
        return $this->belongsToMany(Task::class, 'links')->withPivot('id', 'role');
    }
}

enum AssignmentAttribute: string implements HasAttribute
{
    case Role = 'role';

    public function getAttribute(): AttributeDefinition
    {
        return AttributeDefinition::make($this)
            ->rules(['required', 'string'])
            ->options(['manager' => 'Manager', 'contributor' => 'Contributor'])
            ->authorizeView(static fn (?Project $record): Response => $record?->getKey() === 1 ? Response::allow() : Response::deny());
    }
}

class Task extends Model
{
    public $timestamps = false;
}

class RenameTask
{
    public function __invoke(Task $task): void
    {
        $task->name = 'Renamed';
        $task->saveOrFail();
    }
}

class ViewProject extends ViewRecord
{
    public function getTabComponents(): array
    {
        return parent::getTabComponents() + ['summary' => Tab::make('Summary')->schema([TextEntry::make('name')])];
    }
}

class TasksRelationManager extends RelationManager
{
    protected string $relationship = 'tasks';

    public function configureTable(Table $table): Table
    {
        return $table->modifyQueryUsing(static fn (Builder $query) => $query->where('name', 'Review')->orWhere('name', 'Release'));
    }
}

beforeEach(function (): void {
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/relation-managers.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, name text)');
    DB::statement('create table tasks (id integer primary key, project_id integer, name text)');
    DB::statement('create table links (id integer primary key, project_id integer, task_id integer)');

    DB::statement('alter table links add column role text');

    foreach (['projects', 'tasks', 'links'] as $table) {
        DB::table($table)->insert($this->case[$table]);
    }

    $this->actingAs(new GenericUser(['id' => 1]));
    $this->tasks = Resource::make(Task::class)
        ->authorizeRecordUsing(static fn (Task $record): bool => $record->name !== 'Private')
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('name', '!=', 'Excluded'))
        ->table(Table::make()->columns([TextColumn::make('name')->sortable()])
            ->filters([TextFilter::make('name')])->persistFiltersInSession()
            ->recordActions([
                Action::make('change')->action(static fn (): never => abort(500)),
                Action::make('inspect')->action(Method::make(static fn (Task $record): string => $record->name)),
            ]));
    $this->view = ViewRecord::route('/{record}');
    $this->edit = EditRecord::route('/{record}/edit');
    $this->related = ManageRelatedRecords::route('/{record}/tasks')->relationship('tasks')->relatedResource($this->tasks);
    $this->projects = Resource::make(Project::class)->recordTitleAttribute('name')
        ->infolist(Schema::make()->components([TextEntry::make('name')]))
        ->form(Schema::make()->components([TextInput::make('name')]))
        ->actions([EditAction::make()])
        ->pages([
            'view' => $this->view,
            'edit' => $this->edit,
            'tasks' => $this->related,
            'details' => ViewProject::route('/{record}/details')->combinedRelationManagerTabsWithContent(),
        ]);
    $this->panel = Panel::make('app')->resources([$this->projects, $this->tasks]);
});

it('loads visible tabs on demand and rechecks both policies', function (): void {
    $this->projects->relations([
        'work' => RelationGroup::make('Work', [TasksRelationManager::make()->relatedResource($this->tasks)])
            ->tab(static fn (Tab $tab, Project $ownerRecord): Tab => $tab
                ->badge(static fn (): string => $ownerRecord->name)
                ->badgeColor(static fn (string $badge): string => $ownerRecord->name === $badge ? 'success' : 'danger')
                ->lazyLoadedBadge()),
        'empty' => RelationGroup::make('Empty', [RelationManager::make('links')->visible(false)]),
        7 => RelationManager::make('links')->relatedResource($this->tasks)->title('Links')
            ->loadingPlaceholder(static fn (Project $ownerRecord): HtmlString => new HtmlString('<span>' . e($ownerRecord->name) . '</span>')),
    ]);
    $this->view->combinedRelationManagerTabsWithContent()->relationManagerTabsInQueryString('tab', history: true);
    $this->panel->register();
    $url = '/app/projects/1';
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertJsonCount(3, 'props.page.schema.0.schema')
        ->assertJsonPath('props.page.schema.0.props.tabQueryStringKey', 'tab')
        ->assertJsonPath('props.page.schema.0.props.tabQueryStringHistory', true)
        ->assertJsonPath('props.page.schema.0.schema.0.props.label', $this->case['viewTab'])->assertDontSee('Review')
        ->assertJsonPath('props.page.schema.0.schema.2.schema.0.lazyLoaded.placeholder', '<span>Atlas</span>')
        ->assertJsonMissingPath('props.page.schema.0.schema.1.props.badge');
    $badge = ['component' => 'relationManagerTabs.work', 'method' => 'getBadge'];
    $this->postJson($url, $badge)->assertOk()->assertJsonPath('result.props.badge', 'Atlas')->assertJsonPath('result.props.badgeColor', 'success');
    $request = ['component' => 'relationManagerTabs.work.relation-work-0', 'method' => 'filament:load'];
    $this->postJson($url, $request)->assertOk()->assertJsonPath('result.schema.0.props.total', 1)
        ->assertSee('Review')->assertSee('inspect')->assertDontSee('change')->assertDontSee('Release');
    app()->setLocale('ar');
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.schema.0.props.label', $this->case['arabicViewTab']);
    $this->tasks->authorizeResourceUsing(static fn (): bool => false);
    $this->postJson($url, $request)->assertNotFound();
    $this->postJson($url, $badge)->assertNotFound();
    $this->get($url . '/tasks')->assertForbidden();
    $this->tasks->authorizeResourceUsing(static fn (): bool => true);
    $this->projects->authorizeRecordUsing(static fn (): bool => false);
    $this->postJson($url, $request)->assertStatus($this->case['denied']);
    $this->get($url . '/tasks')->assertNotFound();
});

it('binds a shared table definition independently for each manager', function (): void {
    $table = $this->tasks->getTable();
    $this->projects->relations([
        'tasks' => RelationManager::make('tasks')->relatedResource($this->tasks)->table(static fn (): Table => $table)->lazyLoaded(false),
        'links' => RelationManager::make('links')->relatedResource($this->tasks)->table(static fn (): Table => $table)->lazyLoaded(false)->readOnly(false),
    ]);
    DB::table('links')->where('task_id', 13)->delete();
    $this->panel->register();
    $tabs = $this->get('/app/projects/1', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.1.schema');
    expect($tabs[0]['schema'][0]['schema'][0]['props']['total'])->toBe(3)
        ->and($tabs[1]['schema'][0]['schema'][0]['props']['total'])->toBe(1)
        ->and(json_encode($tabs[0]))->not->toContain('change')
        ->and(json_encode($tabs[1]))->toContain('change');
});

it('keeps custom content tabs when all managers are hidden', function (): void {
    $this->projects->relations(['tasks' => RelationManager::make('tasks')->visible(false)]);
    $this->panel->register();
    $this->get('/app/projects/1/details', ['X-Inertia' => 'true'])->assertOk()->assertJsonCount(2, 'props.page.schema.0.schema')
        ->assertJsonPath('props.page.schema.0.schema.1.props.label', 'Summary');
});

it('saves the owner form when combined with page-specific managers', function (): void {
    $this->edit->combinedRelationManagerTabsWithContent()
        ->headerActions([Action::make('refresh')->refreshForm('edit')])
        ->relationManagers(['work' => RelationManager::make('tasks')->relatedResource($this->tasks)
            ->lazyLoaded(false)
            ->table(static fn (Table $table): Table => $table->headerActions([
                Action::make('summary')->label(static fn (Context $context, Project $ownerRecord): string => $context->getSubject() === null ? "{$ownerRecord->name} tasks" : 'Owner summary'),
            ]))]);
    $this->panel->register();
    $page = $this->get('/app/projects/1/edit', ['X-Inertia' => 'true'])->assertOk()->assertSee('Atlas tasks')->json('props.page');
    $form = $page['schema'][0]['schema'][0]['schema'][0];
    expect($page['headerActions'][0]['props']['refreshForm']['form'])->toBe($form['key']);
    $this->postJson($page['methodsUrl'], [
        'component' => $form['key'], 'method' => 'submit', 'state' => ['name' => 'Updated'], 'editBaseline' => $form['props']['editBaseline'],
    ])->assertOk();
    expect(Project::findOrFail(1)->name)->toBe('Updated')->and(Task::findOrFail(11)->name)->toBe('Review');
});

it('applies the related model’s gate without a related resource', function (): void {
    Gate::before(static function (GenericUser $user, string $ability, array $arguments): ?bool {
        $record = $arguments[0] ?? null;

        return $ability === 'view' && $record instanceof Task && $record->name === 'Private' ? false : null;
    });
    $this->related->relatedResource(null)->table(Table::make()->columns([TextColumn::make('name')])->recordUrl('/task'));
    $this->panel->register();
    $url = '/app/projects/1/tasks';
    $table = $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertSee('Excluded')->assertSee('Private')->json('props.page.schema.0');
    expect($table['props']['total'])->toBe(4)
        ->and($table['props']['hasRecordUrl'])->toBeFalse()
        ->and($table['props']['records'][0]['hasRecordUrl'])->toBeTrue()
        ->and($table['props']['records'][2])->not->toHaveKey('hasRecordUrl');
    $this->postJson($url, ['component' => $table['key'], 'method' => 'openRecord', 'arguments' => ['key' => '14']])->assertNotFound();
});

it('supplies the owner relationship to a table action unless the action sets one', function (bool $reuseResource): void {
    $this->related->relatedResource($reuseResource ? $this->tasks : null)
        ->table(static fn (Table $table): Table => $table->key('tasks')->columns([TextColumn::make('name')])->headerActions([
            CreateAction::make()->schema([TextInput::make('name')]),
            CreateAction::make('other')->relationship(static fn () => Project::findOrFail(2)->tasks())->schema([TextInput::make('name')]),
        ]));
    $this->panel->register();

    foreach (['create' => 1, 'other' => 2] as $action => $owner) {
        $this->postJson('/app/projects/1/tasks', [
            'component' => "tasks.headerActions.{$action}", 'method' => 'applySurface',
            'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
                'component' => 'form', 'method' => 'submit', 'state' => ['name' => $action], 'arguments' => (object) [],
            ]],
        ])->assertOk()->assertJsonPath('result.completion.close', true);
        expect(Task::where('name', $action)->sole()->project_id)->toBe($owner);
    }
})->with([false, true]);

it('resolves read actions against current links and rejects writes on the view page', function (): void {
    $this->projects->relations(['tasks' => RelationManager::make('tasks')->relatedResource($this->tasks)]);
    $this->panel->register();
    $run = fn (string $key, string $action = 'inspect') => $this->postJson('/app/projects/1', [
        'component' => 'relation-tasks.tasks.recordActions-' . bin2hex($key) . '.' . $action,
        'method' => 'action',
        'table' => ['component' => 'relation-tasks.tasks', 'key' => $key],
    ]);
    $run('11')->assertOk()->assertJsonPath('result', 'Review');
    $run('11', 'change')->assertNotFound();
    $run('14')->assertNotFound();
    DB::table('tasks')->where('id', 11)->update(['project_id' => 2]);
    $run('11')->assertNotFound();
});

it('leaves out writing cell actions on a view manager without shifting the others', function (): void {
    $this->projects->relations(['tasks' => RelationManager::make('tasks')->relatedResource($this->tasks)->lazyLoaded(false)
        ->table(static fn (Table $table): Table => $table->columns([
            TextColumn::make('name')->action(Action::make('rename')->action(static fn (): string => 'Renamed')),
            TextColumn::make('summary')->state(static fn (): string => 'Summary')->action(Action::make('peek')->action(Method::make(static fn (Task $record): string => "Peek {$record->name}"))),
        ]))]);
    $this->panel->register();
    $key = 'relation-tasks.tasks.recordActions-' . bin2hex('11');
    $this->postJson('/app/projects/1', ['component' => 'relation-tasks.tasks', 'method' => 'getRecords'])->assertOk()
        ->assertJsonMissingPath('result.records.0.cellTargets.name')
        ->assertJsonPath('result.records.0.cellTargets.summary.action.key', "{$key}.peek");
    $run = fn (string $action) => $this->postJson('/app/projects/1', [
        'component' => "{$key}.{$action}",
        'method' => 'action',
        'table' => ['component' => 'relation-tasks.tasks', 'key' => '11'],
    ]);
    $run('peek')->assertOk()->assertJsonPath('result', 'Peek Review');
    $run('rename')->assertNotFound();
});

it('limits nested modal actions to reads on a view manager', function (): void {
    $this->projects->relations(['tasks' => RelationManager::make('tasks')->relatedResource($this->tasks)
        ->table(static fn (Table $table): Table => $table->recordActions([
            Action::make('details')->modal(Modal::make()->schema([
                Action::make('change')->action(static fn (): string => 'Changed'),
                Action::make('inspect')->action(Method::make(static fn (): string => 'Details')),
            ])),
        ]))]);
    $this->panel->register();
    $invoke = fn (string $component, string $method) => $this->postJson('/app/projects/1', [
        'component' => 'relation-tasks.tasks.recordActions-' . bin2hex('11') . '.details',
        'method' => $method,
        'table' => ['component' => 'relation-tasks.tasks', 'key' => '11'],
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => $component, 'method' => 'action', 'state' => (object) [], 'arguments' => (object) [],
        ]],
    ]);
    $invoke('inspect', 'readSurface')->assertOk()->assertJsonPath('result.result', 'Details');
    $invoke('change', 'surface')->assertForbidden();
});

it('rechecks membership of retained bulk targets after a link is removed', function (): void {
    $this->tasks->actions([Action::make('rename')->action(RenameTask::class)]);
    $this->related->relationship('links')->table(static fn (Table $table): Table => $table
        ->toolbarActions([BulkAction::make('rename')])->deselectAllRecordsWhenFiltered(false));
    $this->panel->register();
    $url = '/app/projects/1/tasks';
    $token = $this->postJson($url, [
        'component' => 'tasks', 'method' => 'getRecords', 'arguments' => ['select' => ['11']],
    ])->assertOk()->json('result.recordSelection.token');
    DB::table('links')->where('task_id', 11)->delete();
    $this->postJson($url, [
        'component' => 'tasks.toolbarActions.rename', 'method' => 'action',
        'table' => ['component' => 'tasks', 'selection' => $token],
    ])->assertOk()->assertJsonPath('result.bulkResults.0.status', 'rejected');
    expect(Task::findOrFail(11)->name)->toBe('Review');
});

it('deletes only selected records that still belong to the owner', function (): void {
    $this->related->relationship('tasks')->table(static fn (Table $table): Table => $table->toolbarActions([DeleteBulkAction::make()]));
    $this->panel->register();
    $url = '/app/projects/1/tasks';
    $token = $this->postJson($url, [
        'component' => 'tasks', 'method' => 'getRecords', 'arguments' => ['selectAll' => true],
    ])->assertOk()->json('result.recordSelection.token');
    DB::table('tasks')->where('id', 13)->update(['project_id' => 2]);

    $this->postJson($url, [
        'component' => 'tasks.toolbarActions.delete', 'method' => 'action',
        'table' => ['component' => 'tasks', 'selection' => $token],
    ])->assertOk()
        ->assertJsonPath('result.bulkResults', [['key' => '11', 'status' => 'completed'], ['key' => '13', 'status' => 'rejected']])
        ->assertJsonPath('result.message', 'Deleted 1 of 2. 1 could not be deleted.');

    expect(DB::table('tasks')->orderBy('id')->pluck('id')->all())->toBe([12, 13, 14, 15]);
});

it('isolates persisted filters by owner and reuses the same scoped list on a dedicated page', function (): void {
    $this->projects->relations(['tasks' => RelationManager::make('tasks')->relatedResource($this->tasks)->lazyLoaded(false)]);
    $this->panel->register();
    $url = '/app/projects/1';
    $this->get($url . '/tasks', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.title', $this->case['pageTitle'])
        ->assertJsonPath('props.page.schema.0.props.total', 3)->assertSee('change')->assertSee('Private')->assertDontSee('Excluded')
        ->assertJsonMissingPath('props.page.schema.0.props.records.2.recordActions');
    $this->postJson($url, ['component' => 'relation-tasks.tasks', 'method' => 'getRecords', 'arguments' => ['filters' => ['name' => 'Review']]])->assertOk()->assertJsonPath('result.total', 1);
    $this->get('/app/projects/2', ['X-Inertia' => 'true'])->assertOk()->assertSee('Release')->assertDontSee('Review');
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertSee('Review')->assertJsonPath('props.page.schema.1.schema.0.props.total', 1);
    $this->postJson($url, ['component' => 'relation-tasks.tasks', 'method' => 'getRecords', 'arguments' => ['page' => 1]])->assertOk()->assertJsonPath('result.total', 3);
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.1.schema.0.props.total', 3);
    app()->setLocale('ar');
    $rows = $this->get($url . '/tasks', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.title', $this->case['arabicPageTitle'])->json('props.page.schema.0.props.records');
    expect(array_column($rows, 'key'))->toBe($this->case['visibleKeys']);
});

it('counts only matching links for each owner in table tab badges', function (): void {
    $this->related->relationship('links')->table(static fn (Table $table): Table => $table
        ->allowDuplicates()
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('name', 'Review'))
        ->listTabs(['all' => ListTab::make()->badge()], default: 'all'));
    $this->panel->register();
    $badges = ['component' => 'tasks', 'method' => 'getTabBadges'];
    $this->postJson('/app/projects/1/tasks', $badges)->assertOk()->assertJsonPath('result.all', '3');
    $this->postJson('/app/projects/2/tasks', $badges)->assertOk()->assertJsonPath('result.all', '1');
});

it('summarizes each link on the page and across groups for one owner', function (bool $groupsOnly): void {
    $group = Group::make('name')->getTitleFromRecordUsing(static fn (Record $record): string => "Task {$record->key}");
    $this->tasks->list(RecordList::make()->groups([$group])->defaultGroup('name', 'desc')->summarize('name', Count::make()));
    $this->related->relationship('links')->table(static fn (Table $table): Table => $table->allowDuplicates()->paginated([2])->groupsOnly($groupsOnly));
    $this->panel->register();
    $url = '/app/projects/1/tasks';
    $response = $this->get($url, ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.summaries.all.columns.name.0.state', '5');

    if ($groupsOnly) {
        $response->assertJsonPath('props.page.schema.0.props.groupSummaries.0.heading', 'Task 11')
            ->assertJsonPath('props.page.schema.0.props.groupSummaries.1.heading', 'Task 13');

        return;
    }

    $response->assertJsonPath('props.page.schema.0.props.summaries.page.columns.name.0.state', '2');
    $this->postJson($url, ['component' => 'tasks', 'method' => 'getRecords', 'arguments' => ['page' => 2]])->assertOk()
        ->assertJsonPath('result.groupSummaries.0.key', 'Review')
        ->assertJsonPath('result.groupSummaries.0.columns.name.0.state', '3');
})->with([false, true]);

it('restores applied query builder inputs when visiting the owner again', function (): void {
    $this->related->table(static fn (Table $table): Table => $table->filters([QueryBuilder::make()->constraints([TextConstraint::make('name')])]));
    $this->panel->register();
    $filters = ['queryBuilder' => ['boolean' => 'and', 'rules' => [
        ['constraint' => 'name', 'operator' => 'equals', 'settings' => ['text' => 'Review']],
    ]]];
    $url = '/app/projects/1/tasks';
    $this->postJson($url, ['component' => 'tasks', 'method' => 'getRecords', 'arguments' => ['filters' => $filters]])->assertOk()->assertJsonPath('result.total', 1);
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.total', 1);
});

it('passes the related key to custom URLs for every link to the same task', function (): void {
    $this->related->relationship('links')->table(static fn (Table $table): Table => $table->allowDuplicates()
        ->recordUrl(static fn (Record $record): string => '/tasks/' . $record->key));
    $this->panel->register();

    foreach (['31', '29'] as $key) {
        $this->postJson('/app/projects/1/tasks', ['component' => 'tasks', 'method' => 'openRecord', 'arguments' => ['key' => $key]])
            ->assertOk()->assertJsonPath('result', '/tasks/11');
    }

    $this->tasks->authorizeRecordUsing(static fn (Task $record): bool => $record->getKey() !== 11);
    $table = $this->get('/app/projects/1/tasks', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props');
    $rows = array_column($table['records'], column_key: null, index_key: 'key');
    expect($table['total'])->toBe(5)
        ->and($rows[31])->not->toHaveKeys(['recordActions', 'hasRecordUrl'])
        ->and($rows[21])->toHaveKeys(['recordActions', 'hasRecordUrl']);
    $this->postJson('/app/projects/1/tasks', ['component' => 'tasks', 'method' => 'openRecord', 'arguments' => ['key' => '31']])->assertNotFound();
    $this->postJson('/app/projects/1/tasks', [
        'component' => 'tasks.recordActions-' . bin2hex('29') . '.inspect',
        'method' => 'action',
        'table' => ['component' => 'tasks', 'key' => '29'],
    ])->assertNotFound();
});

it('recovers an action receipt using the task behind a duplicate link', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    $rename = $this->tasks->actions([
        Action::make('rename')->retryable()->authorizeResultUsing(static fn (): bool => true)->action(RenameTask::class),
    ])->getAction('rename');
    $this->related->relationship('links')->table(static fn (Table $table): Table => $table->allowDuplicates()->recordActions([$rename]));
    $this->panel->register();
    $requestId = fake()->uuid();
    $request = static fn (string $key, string $method = 'actionResult'): array => [
        'component' => 'tasks.recordActions-' . bin2hex($key) . '.rename',
        'method' => $method,
        'table' => ['component' => 'tasks', 'key' => $key],
        'arguments' => ['requestId' => $requestId],
    ];
    $url = '/app/projects/1/tasks';
    $this->postJson($url, $request('31', 'action'))->assertOk();
    expect(Task::findOrFail(11)->name)->toBe('Renamed');
    $this->postJson($url, $request('31'))->assertOk()->assertJsonPath('result.outcome', 'success');
    $this->postJson($url, $request('21'))->assertNotFound();

    Task::destroy(11);
    $this->postJson($url, $request('11'))->assertNotFound();
});

it('disables bulk actions and reordering only when the table uses link keys', function (): void {
    $this->tasks->actions([Action::make('rename')->action(RenameTask::class)]);
    $this->related->relationship('links')->table(static fn (Table $table): Table => $table
        ->allowDuplicates(static fn (Project $ownerRecord): bool => $ownerRecord->getKey() === 1)
        ->toolbarActions(ActionGroup::make('tools')->actions([BulkAction::make('rename')]))
        ->reorderable('name'));
    $this->panel->register();
    $url = '/app/projects/1/tasks';
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertSee('inspect')->assertDontSee('rename')
        ->assertJsonMissingPath('props.page.schema.0.props.reorderRecordsTriggerAction')
        ->assertJsonMissingPath('props.page.schema.0.props.records.0.selectable');
    $this->postJson($url, ['component' => 'tasks.toolbarActions.tools.rename', 'method' => 'action'])->assertNotFound();
    $this->postJson($url, ['component' => 'tasks', 'method' => 'reorderTable'])->assertNotFound();
    $this->get('/app/projects/2/tasks', ['X-Inertia' => 'true'])->assertOk()->assertSee('rename')
        ->assertJsonPath('props.page.schema.0.props.records.0.selectable', true);
});

it('orders duplicate links in the final direction of a custom sort', function (): void {
    $this->related->relationship('links')->table(static fn (Table $table): Table => $table->allowDuplicates()->columns([
        TextColumn::make('name')->sortable(query: static fn (Builder $query, string $direction): Builder => $query->orderBy('name', $direction)->orderBy('tasks.id')),
    ]));
    $this->panel->register();
    $rows = $this->postJson('/app/projects/1/tasks', [
        'component' => 'tasks', 'method' => 'getRecords', 'arguments' => ['sort' => 'name', 'direction' => 'desc'],
    ])->assertOk()->json('result.records');
    expect(array_column($rows, 'key'))->toBe(['25', '29', '31', '21', '23']);
});

it('pages through tied links once in both directions', function (PaginationMode $mode): void {
    $this->related->relationship('links')->table(static fn (Table $table): Table => $table->allowDuplicates()->paginationMode($mode)->paginated([2]));
    $this->panel->register();
    $read = fn (array $position): array => $this->postJson('/app/projects/1/tasks', ['component' => 'tasks', 'method' => 'getRecords', 'arguments' => $position + ['sort' => 'name', 'direction' => 'desc', 'perPage' => 2]])->assertOk()->json('result');
    $first = $read([]);
    $second = $read($mode === PaginationMode::Cursor ? ['cursor' => $first['nextCursor']] : ['page' => 2]);
    $third = $read($mode === PaginationMode::Cursor ? ['cursor' => $second['nextCursor']] : ['page' => 3]);
    expect(array_column([...$first['records'], ...$second['records'], ...$third['records']], 'key'))->toBe($this->case['descendingLinks']);

    $this->postJson('/app/projects/1/tasks', [
        'component' => 'tasks', 'method' => 'getRecord', 'arguments' => ['linked' => true, 'key' => '23', 'sort' => 'name', 'direction' => 'desc', 'perPage' => 2],
    ])->assertOk()->assertJsonPath('result.record.key', '23')->assertJsonPath('result.record.cells.0.props.state', 'Draft');

    if ($mode === PaginationMode::Cursor) {
        expect($read(['cursor' => $second['previousCursor']])['records'])->toBe($first['records']);
        $this->postJson('/app/projects/1/tasks', [
            'component' => 'tasks.recordActions-' . bin2hex('31') . '.inspect',
            'method' => 'action',
            'table' => ['component' => 'tasks', 'key' => '31', 'sort' => 'name', 'direction' => 'desc', 'perPage' => 2],
        ])->assertOk()->assertJsonPath('result', 'Review');
    }
})->with(PaginationMode::cases());

it('shows the role of each link only when the owner allows it', function (): void {
    foreach ($this->case['roles'] as $link => $role) {
        DB::table('links')->where('id', $link)->update(['role' => $role]);
    }

    $this->related->relationship('assignments')->table(static fn (Table $table): Table => $table->allowDuplicates()->columns([
        TextColumn::make('name'),
        TextColumn::fromPivotAttribute(AssignmentAttribute::Role)->sortable()->searchable(),
    ]));
    $this->panel->register();
    $read = fn (int $project, array $arguments = []) => $this->postJson("/app/projects/{$project}/tasks", ['component' => 'tasks', 'method' => 'getRecords', 'arguments' => $arguments]);
    $roles = static fn (array $records): array => array_combine(array_column($records, 'key'), array_map(static fn (array $record): mixed => $record['cells'][1]['props']['state'] ?? null, $records));

    $table = $this->get('/app/projects/1/tasks', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props');
    expect(array_column($table['columns'], 'name'))->toBe(['name', 'pivot.role'])
        ->and($roles($table['records']))->toBe(array_map(fn (array $record): string => $this->case['roles'][$record['key']], array_column($table['records'], column_key: null, index_key: 'key')))
        ->and(array_column($read(1, ['sort' => 'pivot.role', 'direction' => 'desc'])->assertOk()->json('result.records'), 'key'))->toBe(['23', '31', '29', '21', '25'])
        ->and(array_column($read(1, ['search' => 'contrib'])->assertOk()->json('result.records'), 'key'))->toBe(['25', '21']);

    $orion = $this->get('/app/projects/2/tasks', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('ontributor')->json('props.page.schema.0.props');
    expect(array_column($orion['columns'], 'name'))->toBe(['name'])
        ->and($orion['records'][0]['cells'])->toHaveCount(1);
    $read(2, ['sort' => 'pivot.role'])->assertUnprocessable();
    $read(2, ['search' => 'contrib'])->assertUnprocessable();
});

it('shows the first link’s role when a task appears once', function (): void {
    foreach ($this->case['roles'] as $link => $role) {
        DB::table('links')->where('id', $link)->update(['role' => $role]);
    }

    $this->related->relationship('assignments')->table(static fn (Table $table): Table => $table->columns([
        TextColumn::make('name'),
        TextColumn::fromPivotAttribute(AssignmentAttribute::Role),
    ]));
    $this->panel->register();
    $records = $this->get('/app/projects/1/tasks', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.records');

    expect(array_combine(array_column($records, 'key'), array_map(static fn (array $record): mixed => $record['cells'][1]['props']['state'], $records)))
        ->toBe([11 => $this->case['roles'][25], 13 => $this->case['roles'][21]]);
});

it('edits the role on the link of a duplicate row and refuses an ambiguous link', function (): void {
    foreach ($this->case['roles'] as $link => $role) {
        DB::table('links')->where('id', $link)->update(['role' => $role]);
    }

    $edit = EditAction::make()
        ->allowPivotAttributes([AssignmentAttribute::Role])
        ->schema([TextInput::make('name')->required(), Select::fromPivotAttribute(AssignmentAttribute::Role)]);
    $this->related->relationship('assignments')->table(static fn (Table $table): Table => $table->allowDuplicates()->recordActions([$edit]));
    $this->panel->register();
    $request = static fn (string $method, array $arguments): array => [
        'component' => 'tasks.recordActions-' . bin2hex('29') . '.edit', 'method' => $method,
        'table' => ['component' => 'tasks', 'key' => '29'], 'arguments' => ['surface' => 'modal', ...$arguments],
    ];
    $open = $this->postJson('/app/projects/1/tasks', $request('prepareSurface', []))->assertOk()
        ->assertJsonPath('result.schema.0.props.state', ['name' => 'Review', 'pivot.role' => $this->case['roles'][29]]);
    $this->postJson('/app/projects/1/tasks', $request('applySurface', ['key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Reviewed', 'pivot.role' => 'contributor'], 'arguments' => (object) [], 'editBaseline' => $open->json('result.schema.0.props.editBaseline'),
    ]]))->assertOk()->assertJsonPath('result.completion.close', true);

    expect(DB::table('links')->where('task_id', 11)->orderBy('id')->pluck('role', 'id')->all())->toBe([25 => 'contributor', 27 => 'contributor', 29 => 'contributor', 31 => 'manager'])
        ->and(Task::findOrFail(11)->name)->toBe('Reviewed');

    $standalone = EditAction::make()->relationship(Project::findOrFail(1)->assignments())->record(Task::findOrFail(11))
        ->allowPivotAttributes([AssignmentAttribute::Role])->schema([TextInput::make('name')]);
    expect(static fn () => $standalone->run(data: ['name' => 'Ambiguous', 'pivot.role' => 'manager']))->toThrow(ActionFailed::class)
        ->and(Task::findOrFail(11)->name)->toBe('Reviewed');
    $standalone->run(data: ['name' => 'Renamed']);
    expect(Task::findOrFail(11)->name)->toBe('Renamed')
        ->and(DB::table('links')->where('task_id', 11)->orderBy('id')->pluck('role')->all())->toBe(['contributor', 'contributor', 'contributor', 'manager']);
});

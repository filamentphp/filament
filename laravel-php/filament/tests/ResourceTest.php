<?php

namespace App\Models;

use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Attribute as AttributeDefinition;
use Filament\Contracts\HasAttribute;
use Filament\Contracts\HasLabel;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\QueryBuilder\Constraints\Constraint;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\QueryBuilder\Constraints\TextConstraint\Operators\ContainsOperator;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\AttributeGroup;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\Indicator;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\InvalidSelection;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Foundation\Auth\User;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LogicException;
use PDO;

use function Filament\Testing\page;

class Project extends Model
{
    protected $hidden = ['organization_id'];

    protected $casts = ['name' => 'string'];

    public function getLabelAttribute(): string
    {
        return "{$this->name} ({$this->status})";
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function organizationWithProjects(): BelongsTo
    {
        return $this->organization()->with('projects');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function firstTask(): HasOne
    {
        return $this->hasOne(Task::class)->orderBy('id');
    }

    public function editors(): BelongsToMany
    {
        return $this->belongsToMany(ProjectMember::class, 'memberships', 'project_id', 'member_id')
            ->whereDate('projects.joined_at', '>', '2025-01-01')
            ->wherePivot('role', 'editor')
            ->whereLike('projects.name', 'A%');
    }

    public function labels(): MorphToMany
    {
        return $this->morphToMany(Label::class, 'labelable');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('position');
    }

    public function getOrganizationNameAttribute(): string
    {
        return $this->organization->name;
    }
}

class ArchivableProject extends Project
{
    use SoftDeletes;

    protected $table = 'projects';
}

class Organization extends Model
{
    protected $casts = ['name' => 'string'];

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }
}

class Task extends Model {}

class Label extends Model {}

class Attachment extends Model {}

enum ProjectSummary: string implements HasAttribute
{
    case Titles = 'tasks.title';
    case Count = 'tasks_count';
    case Organization = 'organization.name';
    case Budget = 'budget';

    public function getAttribute(): AttributeDefinition
    {
        return AttributeDefinition::make($this)->authorizeView(static fn (?Project $record): Response => $record?->budget === 60 ? Response::deny() : Response::allow());
    }
}

enum ProjectStatus: string implements HasLabel
{
    case Open = 'open';

    public function getLabel(): string
    {
        return 'In progress';
    }
}

class ProjectResource extends Resource {}

class ActiveProjectResource extends Resource
{
    protected ?string $model = Project::class;

    public function getAttributes(): array
    {
        return [Attribute::make('name')];
    }

    protected function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('active', true);
    }

    public function getViewAuthorizationResponse(Model | Record $record): Response
    {
        return $record instanceof Model && $record->status === 'open' ? parent::getViewAuthorizationResponse($record) : Response::deny();
    }

    public function configureList(RecordList $list): RecordList
    {
        return $list->filters([TextFilter::make('name')]);
    }

    public function getLists(): array
    {
        return [
            'closed' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('status', 'closed')),
        ];
    }
}

class ProjectRow extends Record implements HasLabel
{
    public function getLabel(): string
    {
        return $this->attributes['name'] . ':' . $this->attributes['budget'];
    }
}

class ProjectBrief extends Model
{
    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;
}

class ProjectMember extends User
{
    protected $table = 'projects';
}

beforeEach(function (): void {
    $this->cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/reads.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, organization_id integer, active boolean, name text, status text, budget integer)');
    DB::table('projects')->insert($this->cases['projects']);
});

it('groups global search results using readable attributes, related values and bounded resource queries', function (): void {
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/global-search.json'), true, flags: JSON_THROW_ON_ERROR);
    $cases['request']['state'] = (object) [];
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::table('organizations')->insert([['id' => 7, 'name' => 'North'], ['id' => 9, 'name' => 'South']]);
    $projects = ProjectResource::make()->globallySearchable()->recordTitleAttribute('name')
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->authorizeRecordUsing(static fn (Project $record): bool => $record->status !== 'closed')
        ->attributes([Attribute::make('name')->searchable(), Attribute::make('status'), Attribute::make('organization.name')->searchable(), Attribute::make('budget')->searchable()->readable(false)])
        ->relationships(['organization'])->globalSearchResultsLimit(2)
        ->globalSearchResultDetails(['Status' => 'status', 'Budget' => 'budget'])
        ->pages(['view' => ResourcePage::route('/{record}'), 'edit' => ResourcePage::route('/{record}/edit')]);
    $catalogue = ProjectResource::make()->slug('catalogue')->pluralModelLabel('catalogue')->globallySearchable()
        ->attributes([Attribute::make('name'), Attribute::make('status')->searchable()])
        ->globallySearchableAttributes(['name'])->globalSearchSort(-1)->globalSearchResultsLimit(1)
        ->globalSearchResultTitle(static fn (Record $record): string => "Item {$record->key}")
        ->globalSearchResultUrl(static fn (Record $record): ?string => $record->key === 1 ? '/items/1' : null);
    $panel = Panel::make('staff')->globalSearchKeyBindings(['command+k', 'ctrl+k'])->globalSearchDebounce(static fn (): int => 250)
        ->resources([$projects, $catalogue])->pages([Page::make('home')]);
    $panel->register();
    $this->get('/staff/home', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.panel.globalSearch', $cases['panel']);
    $this->postJson('/staff/home', $cases['request'])->assertOk()->assertExactJson(['result' => $cases['groups']]);

    foreach ($cases['queries'] as $case) {
        $groups = $panel->getGlobalSearchResults($case['search']);
        expect(array_column(array_merge(...array_column($groups, 'results')), 'url'))->toBe($case['urls']);
    }

    $this->postJson('/staff/home', array_replace($cases['request'], ['arguments' => ['search' => str_repeat('x', 1001)]]))->assertUnprocessable();
    $panel->globalSearch(false);
    $this->postJson('/staff/home', $cases['request'])->assertNotFound();
    expect($panel->getGlobalSearchResults('Oak'))->toBe([]);
    $panel->globalSearch();
    $catalogue->globallySearchable(false);
    $projects->attributes([Attribute::make('name')->searchable(), Attribute::fromAttribute(ProjectSummary::Budget)->searchable()]);
    $matches = $panel->getGlobalSearchResults('Oak')[0]['results'];
    expect(array_column($matches, 'url'))->toBe(['/staff/projects/1', '/staff/projects/5'])
        ->and($matches[0]['details'])->toBe([])
        ->and($matches[1]['details'])->toBe([['label' => 'Budget', 'value' => '30']])
        ->and($panel->getGlobalSearchResults('Oak 60'))->toBe([]);

    DB::statement("alter table projects add column due datetime default '2026-10-12 09:30:00'");
    Project::retrieved(static fn (Project $record) => $record->mergeCasts(['active' => 'boolean', 'status' => ProjectStatus::class, 'due' => 'datetime']));
    $projects->attributes([Attribute::make('name')->searchable(), Attribute::make('status'), Attribute::make('active'), Attribute::make('due')])
        ->globalSearchResultDetails(['Status' => 'status', 'Active' => 'active', 'Due' => 'due']);
    expect($panel->getGlobalSearchResults('Elm')[0]['results'][0]['details'])->toBe([
        ['label' => 'Status', 'value' => 'In progress'],
        ['label' => 'Active', 'value' => 'false'],
        ['label' => 'Due', 'value' => '2026-10-12 09:30:00'],
    ]);

    $projects->authorizeResourceUsing(static fn (): bool => false);
    expect($panel->getGlobalSearchResults('Oak'))->toBe([]);
});

it('bounds global search before loading records and batches related details', function (): void {
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::table('organizations')->insert(['id' => 7, 'name' => 'North']);
    DB::table('projects')->insert(array_fill(0, 51, ['organization_id' => 7, 'name' => 'Pine']));
    $projects = ProjectResource::make()->globallySearchable()->relationships(['organizationWithProjects'])
        ->attributes([Attribute::make('name')->searchable(), Attribute::make('organizationWithProjects.name')])
        ->globalSearchResultDetails(['Organization' => 'organizationWithProjects.name'])
        ->pages(['view' => ResourcePage::route('/{record}')]);
    $panel = Panel::make('staff')->resources([$projects]);
    $panel->register();
    $this->get('/staff/dashboard', ['X-Inertia' => 'true'])->assertOk();

    DB::enableQueryLog();

    foreach (['Fir' => 1, 'Pine' => 50] as $term => $count) {
        DB::flushQueryLog();
        $results = $panel->getGlobalSearchResults($term)[0]['results'];
        expect($results)->toHaveCount($count)
            ->and($results[$count - 1]['details'])->toBe([['label' => 'Organization', 'value' => 'North']])
            ->and(DB::getQueryLog())->toHaveCount(2);
    }

    Organization::retrieved(static fn (Organization $organization) => $organization->makeHidden('name'));
    $projects->globallySearchableAttributes(['name', 'organizationWithProjects.name']);
    expect($panel->getGlobalSearchResults('North'))->toBe([])
        ->and($panel->getGlobalSearchResults('Fir')[0]['results'][0]['details'])->toBe([]);

    DB::statement('create table tasks (id integer primary key, project_id integer, title text)');
    DB::table('tasks')->insert(array_fill(0, 100, ['project_id' => 1, 'title' => 'Design']));
    DB::table('tasks')->insert(['project_id' => 1, 'title' => 'Deploy']);
    $loaded = 0;
    Task::retrieved(static function () use (&$loaded): void {
        $loaded++;
    });
    $projects->relationships(['tasks', 'firstTask'])->attributes([Attribute::make('tasks.title'), Attribute::make('firstTask.title')])
        ->globallySearchableAttributes(['tasks.title'])->globalSearchResultsLimit(1)
        ->globalSearchResultDetails(['First task' => 'firstTask.title']);
    expect($panel->getGlobalSearchResults('Deploy')[0]['results'][0]['details'])->toBe([['label' => 'First task', 'value' => 'Design']])
        ->and($loaded)->toBe(1);
});

it('checks page and edit access before returning a global search destination', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->withHeader('X-Workspace', 'studio');
    $projects = ProjectResource::make()->attributes([Attribute::make('name')->searchable()])->globallySearchable()
        ->actions([EditAction::make()])
        ->authorizeEditUsing(static fn (Project $record): bool => $record->budget === 30 && request()->route('record') === '5' && request()->header('X-Workspace') === 'studio')
        ->pages([
            'view' => ResourcePage::route('/{record}')->authorizeAccess(static fn (): Response => request()->route('record') === '1' ? Response::allow() : Response::deny()),
            'edit' => EditRecord::route('/{record}/edit'),
        ]);
    $other = ProjectResource::make()->slug('other')->pages(['view' => ResourcePage::route('/{record}')->authorizeAccess(Response::deny())]);
    $panel = Panel::make('staff')->resources([$projects, $other])->pages([
        Page::make('dashboard'),
        Page::make('reports')->authorizeAccess(static fn (): Response => request()->query('project') === '5' ? Response::allow() : Response::deny()),
    ]);
    $panel->register();

    foreach (['/staff/dashboard', '/staff/projects/1'] as $origin) {
        $this->get($origin, ['X-Inertia' => 'true'])->assertOk();
        expect(array_column($panel->getGlobalSearchResults('Oak')[0]['results'], 'url'))->toBe(['/staff/projects/1', '/staff/projects/5/edit']);
    }

    $projects->globalSearchResultUrl(static fn (Record $record): string => "/staff/projects/{$record->key}");
    expect(array_column($panel->getGlobalSearchResults('Oak')[0]['results'], 'url'))->toBe(['/staff/projects/1']);
    $projects->globalSearchResultUrl(static fn (Record $record): string => "/staff/reports?project={$record->key}");
    expect(array_column($panel->getGlobalSearchResults('Oak')[0]['results'], 'url'))->toBe(['/staff/reports?project=5']);
    $projects->globalSearchResultUrl(static fn (Record $record): string => "/staff/projects/{$record->key}/edit");
    expect(array_column($panel->getGlobalSearchResults('Oak')[0]['results'], 'url'))->toBe(['/staff/projects/5/edit']);
    $projects->globalSearchResultUrl('/staff/projects/1/edit');
    expect($panel->getGlobalSearchResults('Oak'))->toBe([]);
    $projects->globalSearchResultUrl('/staff/other/7');
    expect($panel->getGlobalSearchResults('Oak'))->toBe([]);

    $this->get('/staff/dashboard', ['X-Inertia' => 'true'])->assertOk();
    $projects->globalSearchResultUrl('reports');
    expect($panel->getGlobalSearchResults('Oak'))->toBe([]);
    $projects->globalSearchResultUrl('https://example.net/staff/reports');
    expect($panel->getGlobalSearchResults('Fir')[0]['results'][0]['url'])->toBe('https://example.net/staff/reports');

    $projects->globalSearchResultUrl(null)
        ->authorizeRecordUsing(static fn (): bool => ! request()->routeIs('*.view'))
        ->authorizeEditUsing(static fn (Project $record): bool => $record->getKey() === 1);
    expect(array_column($panel->getGlobalSearchResults('Oak')[0]['results'], 'url'))->toBe(['/staff/projects/1/edit']);
});

it('reads projects for each panel and caller without a page', function (): void {
    $panels = [
        'staff' => Panel::make('staff')->pages([])->resources([
            Resource::make(Project::class)
                ->modifyQueryUsing(static fn (Builder $query, GenericUser $user) => $query->where('organization_id', $user->tenant))
                ->authorizeResourceUsing(static fn (GenericUser $user): bool => ! ($user->blocked ?? false))
                ->authorizeRecordUsing(static fn (GenericUser $user, Project $record): bool => $user->manager || ($record->status !== 'closed'))
                ->attributes([
                    Attribute::make('name')->sortable(),
                    Attribute::make('status'),
                    AttributeGroup::make('financials')
                        ->readable(static fn (GenericUser $user): bool => $user->manager)
                        ->attributes([Attribute::make('budget')->sortable()]),
                ])
                ->list(RecordList::make()->filters([
                    TextFilter::make('budget'),
                    SelectFilter::make('status')->options(['open' => 'Open', 'closed' => 'Closed']),
                ]))
                ->lists([
                    'summary' => RecordList::make()->paginated([10, 2])->defaultPaginationPageOption(2),
                    'active' => RecordList::make()
                        ->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))
                        ->only(['name', 'status'])
                        ->defaultSort('name')
                        ->paginated([2, 5]),
                    'open' => RecordList::make()
                        ->modifyQueryUsing(static fn (Builder $query) => $query->where('status', 'open'))
                        ->filters(static fn (array $filters): array => [...$filters, TextFilter::make('cost')->attribute('budget')]),
                ]),
        ]),
        'customer' => Panel::make('customer')->pages([])->resources([
            Resource::make(Project::class)
                ->modifyQueryUsing(static fn (Builder $query, GenericUser $user) => $query->where('organization_id', $user->tenant)->where('status', 'open'))
                ->attributes([Attribute::make('name')]),
        ]),
    ];

    foreach ($panels as $panel) {
        $panel->register();
    }

    $this->get('/staff/projects')->assertNotFound();

    foreach ($this->cases['records'] as $case) {
        $this->actingAs(new GenericUser(['id' => 1, 'tenant' => $case['tenant'], 'manager' => $case['manager'] ?? false, 'blocked' => $case['blocked'] ?? false]));
        $record = $panels[$case['panel']]->getResource('projects')->find($case['key'], only: $case['only'] ?? null);
        expect($record?->attributes)->toBe($case['attributes'])
            ->and($record?->key)->toBe($case['attributes'] === null ? null : $case['key']);
    }

    $projects = array_column($this->cases['projects'], null, 'id');

    foreach ($this->cases['lists'] as $case) {
        $this->actingAs(new GenericUser(['id' => 1, 'tenant' => $case['tenant'], 'manager' => $case['manager'] ?? false]));
        $options = Arr::only($case, ['list', 'filters', 'sort', 'direction', 'page', 'perPage']);
        $page = $panels[$case['panel']]->getResource('projects')->paginate(...$options);
        expect($page->total())->toBe($case['total'])
            ->and(array_column($page->items(), 'key'))->toBe($case['keys']);

        foreach ($page->items() as $record) {
            expect($record->attributes)->toBe(Arr::only($projects[$record->key], $case['attributes']));
        }
    }

    $this->actingAs(new GenericUser(['id' => 1, 'tenant' => 7, 'manager' => false]));

    foreach ($this->cases['invalidLists'] as $options) {
        expect(static fn () => $panels['staff']->getResource('projects')->paginate(...$options))
            ->toThrow(InvalidArgumentException::class);
    }
});

it('infers the model and returns just the key until attributes are specified', function (): void {
    $projects = Panel::make('staff')->resources([ProjectResource::class])->getResource('projects');
    expect($projects->find(3)->attributes)->toBe([])
        ->and($projects->paginate()->perPage())->toBe(10);

    $projects->attributes([Attribute::make('label'), Attribute::make('organization_id')]);
    expect($projects->find(3)->attributes)->toBe(['label' => 'Elm (open)']);
});

it('keeps the model, attributes and query declared on a resource class', function (): void {
    app()->instance(ActiveProjectResource::class, ActiveProjectResource::make()->slug('work')->slug(null));
    $projects = Panel::make('staff')->resources([ActiveProjectResource::class])->getResource('projects');
    expect(ActiveProjectResource::make())->toBe($projects)
        ->and($projects->find(1)->attributes)->toBe(['name' => 'Oak'])
        ->and($projects->find(3))->toBeNull()
        ->and($projects->find(4))->toBeNull()
        ->and($projects->paginate()->pluck('key')->all())->toBe([1, 2, 4, 5, 6, 8])
        ->and($projects->paginate(list: 'closed', filters: ['name' => 'Fir'])->pluck('key')->all())->toBe([4])
        ->and($projects->paginate(list: 'closed', filters: ['name' => 'Ash'])->total())->toBe(0)
        ->and(ActiveProjectResource::make(ProjectBrief::class)->getModel())->toBe(ProjectBrief::class);
});

it('groups by day before sorting and keeps undated records separate', function (): void {
    DB::statement('alter table projects add column ordered_at datetime');
    DB::table('projects')->where('id', 1)->update(['ordered_at' => '2026-02-01 08:00:00']);
    DB::table('projects')->where('id', 3)->update(['ordered_at' => '2026-02-01 18:00:00']);
    DB::table('projects')->where('id', 4)->update(['ordered_at' => '2026-02-02 12:00:00']);
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->table(Table::make()->columns([TextColumn::make('name')]))
        ->list(RecordList::make()
            ->groups(static fn (): array => [Group::make('day')->column('ordered_at')->date()])
            ->defaultGroup(static fn (): string => 'day', static fn (): string => 'DESC')
            ->defaultSort('name'))
        ->lists([
            'plain' => RecordList::make()->defaultGroup(null),
            'cursor' => RecordList::make()->paginationMode(PaginationMode::Cursor),
        ]);

    $page = $projects->paginate();
    expect($page->pluck('key')->all())->toBe([4, 3, 1, 6, 5, 8])
        ->and($page->pluck('group.key')->all())->toBe(['2026-02-02', '2026-02-01', '2026-02-01', null, null, null])
        ->and($page->first()->attributes)->toBe(['name' => 'Fir'])
        ->and($projects->paginate(grouping: '')->first()->group)->toBeNull()
        ->and($projects->paginate(list: 'plain')->first()->group)->toBeNull()
        ->and(static fn () => $projects->paginate(list: 'cursor'))->toThrow(InvalidArgumentException::class);
});

it('orders SQL Server groups by day without repeating a custom group column in the sort', function (): void {
    $connection = DB::connection();
    $connection->setQueryGrammar(new SqlServerGrammar($connection));
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('status')->sortable(), Attribute::make('ordered_at')])
        ->list(RecordList::make()->paginationMode(PaginationMode::Simple)->groups([
            Group::make('ordered_at')->date(),
            Group::make('status')->orderQueryUsing(static fn (Builder $query) => $query->orderByDesc('status')),
        ]));

    $queries = $connection->pretend(static function () use ($projects): void {
        $projects->paginate(grouping: 'ordered_at');
        $projects->paginate(sort: 'status', grouping: 'status');
    });

    expect($queries[0]['query'])->toContain('cast([projects].[ordered_at] as date)')
        ->and(str($queries[1]['query'])->afterLast('order by')->substrCount('[status]'))->toBe(1);
});

it('keeps blank values together and separates case-sensitive group keys across pages', function (): void {
    DB::statement('alter table projects add column region text collate nocase');

    foreach ([1 => 'a', 2 => 'A', 3 => 'a', 4 => "\u{00A0}\u{2003}", 5 => null, 6 => '', 8 => '!'] as $key => $region) {
        DB::table('projects')->where('id', $key)->update(['region' => $region]);
    }
    $projects = Resource::make(Project::class)
        ->list(RecordList::make()->defaultGroup('region')->paginated([2]));

    $rows = collect(range(1, 4))->flatMap(static fn (int $page): array => $projects->paginate(page: $page)->items());
    expect($rows->pluck('group.key')->all())->toBe([null, null, null, '!', 'A', 'a', 'a'])
        ->and($rows->pluck('key')->all())->toBe([4, 5, 6, 8, 2, 1, 3]);
});

it('keeps fractional group keys distinct for pivot values supplied by a custom source', function (): void {
    $table = Table::make()
        ->paginated([2])
        ->list(RecordList::make()->defaultGroup('pivot_rate', direction: 'desc')->paginationMode(PaginationMode::Simple))
        ->columns([TextColumn::make('name')])
        ->records(static fn (string $grouping, string $groupingDirection, int $recordsPerPage): Paginator => new Paginator(collect([
            1 => ['name' => 'Oak', 'pivot_rate' => 1.25],
            2 => ['name' => 'Ash', 'pivot_rate' => 1.75],
        ])->sortBy($grouping, descending: $groupingDirection === 'desc'), $recordsPerPage));
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.groupingSettingsHidden', true)
        ->assertJsonPath('props.page.schema.0.props.perPage', 2)
        ->assertJsonPath('props.page.schema.0.props.hasMore', false)
        ->assertJsonPath('props.page.schema.0.props.records.*.group.key', ['1.75', '1.25']);
});

it('preserves group order and the scoped result when custom orders replace each other', function (): void {
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->attributes([Attribute::make('status'), Attribute::make('name')])
        ->list(RecordList::make()
            ->groups([Group::make('status')
                ->getKeyFromRecordUsing(static fn (Record $record, string $column): string => strtoupper($record->attributes[$column]))
                ->getTitleFromRecordUsing(static fn (): string => 'Orders')
                ->getDescriptionFromRecordUsing(static fn (string $title): string => "{$title} by status")
                ->orderQueryUsing(static fn (Builder $query) => $query->orWhere('organization_id', 9)->orderByRaw('status = ? desc', ['open']))])
            ->sort('priority', static fn (Builder $query) => $query->reorder()->orderByRaw('name = ? desc', ['Oak'])));

    $page = $projects->paginate(sort: 'priority', grouping: 'status');
    expect($page->pluck('key')->all())->toBe([1, 5, 8, 3, 6, 4])
        ->and($page->first()->group)->toBe(['id' => 'status', 'key' => 'OPEN', 'title' => 'Orders', 'description' => 'Orders by status'])
        ->and($page->last()->group['key'])->toBe('CLOSED');
});

it('presents the list grouping without exposing hidden fields or changing the columns', function (): void {
    $table = Table::make()
        ->query(Project::query()->where('organization_id', 7))
        ->list(RecordList::make()->groups([
            Group::make('status')->label(static fn (): string => 'Stage')->collapsible()->titlePrefixedWithLabel(false)
                ->getTitleFromRecordUsing(static fn (Record $record): string => implode(':', $record->attributes)),
            'organization_id',
        ])->defaultGroup('status')->modifyQueryUsing(static fn (Builder $query) => $query->whereKey([1, 2, 4])))
        ->columns([TextColumn::make('funded')->requires(['budget'])->state(static fn (Record $record): bool => $record->attributes['budget'] > 50)])
        ->collapsedGroupsByDefault(static fn (): bool => true)
        ->groupingSettingsInDropdownOnDesktop()
        ->groupingDirectionSettingHidden()
        ->groupRecordsTriggerAction(static fn (Action $action): Action => $action->button()->label('Group projects'));
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $read = static fn (array $arguments = []): array => ['component' => 'table', 'method' => 'getRecords', 'arguments' => (object) $arguments];

    $this->postJson('/admin/overview', $read())->assertOk()
        ->assertJsonPath('result.groups', [['id' => 'status', 'label' => 'Stage']])
        ->assertJsonPath('result.groupRecordsTriggerAction.label', 'Group projects')
        ->assertJsonPath('result.groupingDirectionSettingHidden', true)
        ->assertJsonPath('result.collapsedGroupsByDefault', true)
        ->assertJsonPath('result.titlePrefixedWithLabel', false)
        ->assertJsonPath('result.records.*.key', ['4', '1'])
        ->assertJsonPath('result.records.0.group.key', 'closed')
        ->assertJsonPath('result.records.0.group.title', 'closed')
        ->assertJsonCount(1, 'result.records.0.cells');
    $this->postJson('/admin/overview', $read(['grouping' => '']))->assertOk()->assertJsonMissingPath('result.records.0.group');
    $this->postJson('/admin/overview', $read(['grouping' => 'organization_id']))->assertJsonValidationErrors('arguments.grouping');
    $this->postJson('/admin/overview', $read(['grouping' => []]))->assertJsonValidationErrors('arguments.grouping');
});

it('seeks both ways through matching records without counting or skipping ties', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->table(Table::make()->columns([TextColumn::make('name')->sortable()])->paginated([2, 5])->paginationMode(PaginationMode::Simple))
        ->lists([
            'recent' => RecordList::make()->paginationMode(static fn (GenericUser $user): ?PaginationMode => $user->id === 1 ? PaginationMode::Cursor : null),
            'counted' => RecordList::make()->paginationMode(PaginationMode::Default),
            'inherited' => RecordList::make()->paginationMode(PaginationMode::Default)->paginationMode(null),
        ]);

    $table = $projects->getTableForList('recent')->paginationMode(PaginationMode::Default);
    expect($table->getPaginationMode())->toBe(PaginationMode::Default)
        ->and($table->paginationMode(null)->getPaginationMode())->toBe(PaginationMode::Cursor);

    DB::enableQueryLog();
    $simple = $projects->paginate(page: 3);
    expect($simple->pluck('key')->all())->toBe([6, 8])
        ->and($simple->hasMorePages())->toBeFalse()
        ->and(DB::getQueryLog())->toHaveCount(1);

    DB::flushQueryLog();
    $read = static fn (?string $cursor = null) => $projects->paginate(list: 'recent', sort: 'name', direction: 'desc', cursor: $cursor);
    $first = $read();
    $cursor = $first->nextCursor()->encode();
    $second = $read($cursor);
    $previous = $read($second->previousCursor()->encode());
    expect($first->pluck('key')->all())->toBe([8, 5])
        ->and($second->pluck('key')->all())->toBe([1, 4])
        ->and($previous->pluck('key')->all())->toBe([8, 5])
        ->and($previous->previousCursor())->toBeNull()
        ->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(5)
        ->and(implode(' ', array_column(DB::getQueryLog(), 'query')))->not->toContain('offset', 'count(')
        ->and(static fn () => $read($cursor . 'x'))->toThrow(InvalidSelection::class)
        ->and(static fn () => $projects->paginate(list: 'recent', sort: 'name', cursor: $cursor))->toThrow(InvalidSelection::class)
        ->and(static fn () => $projects->paginate(cursor: $cursor))->toThrow(InvalidSelection::class);

    $this->actingAs(new GenericUser(['id' => 2]));
    expect($projects->paginate(list: 'counted')->total())->toBe(6)
        ->and($projects->paginate(list: 'inherited'))->toBeInstanceOf(Paginator::class)
        ->and($read())->toBeInstanceOf(Paginator::class);
});

it('seeks by the raw binary key when an accessor changes the displayed key', function (string $type): void {
    DB::statement("create table documents (id {$type} primary key, rank blob)");
    DB::statement("insert into documents values (cast(x'ff41' as {$type}), x'03'), (cast(x'ff42' as {$type}), x'02'), (cast(x'ff43' as {$type}), x'02')");
    $model = new class extends Project
    {
        protected $table = 'documents';

        protected $keyType = 'string';

        public $incrementing = false;

        public function getIdAttribute(string $value): string
        {
            return bin2hex($value);
        }
    };
    $documents = Resource::make($model::class)->slug('documents')
        ->attributes([Attribute::make('rank')->sortable()])
        ->list(RecordList::make()->paginated([2])->paginationMode(PaginationMode::Cursor));
    $first = $documents->paginate();
    $second = $documents->paginate(cursor: $first->nextCursor()->encode());
    $sorted = $documents->paginate(sort: 'rank');

    expect($second->pluck('key')->all())->toBe(['ff43'])
        ->and($documents->paginate(sort: 'rank', cursor: $sorted->nextCursor()->encode())->pluck('key')->all())->toBe(['ff41']);
})->with(['text', 'blob']);

it('seeks by a single mapped column and rejects a custom cursor default', function (): void {
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->table(Table::make()->columns([TextColumn::make('name')->sortable(['budget'])]))
        ->list(RecordList::make()->paginated([2])->paginationMode(PaginationMode::Cursor)
            ->sort('priority', query: static fn (Builder $query) => $query->orderByDesc('budget'))
            ->defaultSort('name'))
        ->lists(['invalid' => RecordList::make()->defaultSort('priority')]);

    $first = $projects->paginate();
    $second = $projects->paginate(cursor: $first->nextCursor()->encode());
    expect($first->pluck('key')->all())->toBe([6, 4])
        ->and($first->first()->attributes)->toBe(['name' => 'Ash'])
        ->and($second->pluck('key')->all())->toBe([5, 3])
        ->and($projects->paginate(cursor: $second->previousCursor()->encode())->pluck('key')->all())->toBe([6, 4])
        ->and(static fn () => $projects->paginate(list: 'invalid'))->toThrow(InvalidArgumentException::class, 'Cursor pagination requires a single sort column.');
});

it('keeps nulls in database order when a cursor splits a group of ties', function (): void {
    DB::table('projects')->whereIn('id', [1, 3, 4])->update(['name' => null]);
    $projects = Resource::make(Project::class)->attributes([Attribute::make('name')->sortable()])
        ->list(RecordList::make()->paginated([2])->paginationMode(PaginationMode::Cursor));
    $read = static fn (?string $cursor = null) => $projects->paginate(sort: 'name', cursor: $cursor);
    $first = $read();
    $second = $read($first->nextCursor()->encode());
    $third = $read($second->nextCursor()->encode());
    expect($first->pluck('key')->all())->toBe([1, 3])
        ->and($second->pluck('key')->all())->toBe([4, 2])
        ->and($third->pluck('key')->all())->toBe([6, 5])
        ->and($read($third->previousCursor()->encode())->pluck('key')->all())->toBe([4, 2])
        ->and($read($second->previousCursor()->encode())->pluck('key')->all())->toBe([1, 3]);
});

it('supplies table bindings and defaults to the list once without evaluating presentation', function (): void {
    $projects = new class(Project::class) extends Resource
    {
        public int $calls = 0;

        public function configureTable(Table $table): Table
        {
            $this->calls++;

            return $table->filters([SelectFilter::make('status')->options(['open' => 'Open'])])->defaultSort('name')->paginated([2, 5]);
        }

        public function configureList(RecordList $list): RecordList
        {
            expect($list->getPaginationPageOptions())->toBe([2, 5]);

            return $list->defaultPaginationPageOption(5);
        }
    };
    $table = Table::make()->columns([
        TextColumn::make('name')->sortable()->formatStateUsing(static fn (): never => throw new LogicException),
        TextColumn::make('status')->label(static fn (): never => throw new LogicException),
        TextColumn::make('budget')->state(static fn (): never => throw new LogicException),
    ]);
    $projects->table($table)->lists(['active' => RecordList::make()
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))
        ->paginated([2, 10])
        ->defaultPaginationPageOption(2)]);

    $page = $projects->paginate(list: 'active', filters: ['status' => 'open']);
    expect($page->pluck('key')->all())->toBe([2, 6])
        ->and($projects->calls)->toBe(1)
        ->and($projects->paginate(sort: 'name', direction: 'desc')->pluck('key')->all())->toBe([8, 5, 1, 4, 3])
        ->and($projects->find(1)->attributes)->toBe(['name' => 'Oak', 'status' => 'open'])
        ->and($projects->getTable())->not->toBe($table);

    $projects->list(null);
    expect($projects->paginate(list: 'active')->perPage())->toBe(2)
        ->and(static fn () => $projects->paginate(list: 'active', filters: ['status' => 'open']))->toThrow(InvalidSelection::class);
});

it('keeps explicit resource attributes authoritative and details out of table projections', function (): void {
    $table = Table::make()->columns([TextColumn::make('name')->sortable(), TextColumn::make('status')]);
    $projects = Resource::make(Project::class)->table($table)->attributes([Attribute::make('budget'), Attribute::make('name'), Attribute::make('status')->readable(false)]);

    expect($projects->find(1)->attributes)->toBe(['budget' => 60, 'name' => 'Oak'])
        ->and($projects->paginate()->first()->attributes)->toBe(['name' => 'Oak'])
        ->and(static fn () => $projects->paginate(sort: 'name'))->toThrow(InvalidSelection::class)
        ->and($projects->list(RecordList::make()->only(['budget']))->paginate()->first()->attributes)->toBe(['budget' => 60]);

    foreach ([[], static fn (): array => []] as $attributes) {
        expect($projects->attributes($attributes)->find(1)->attributes)->toBe([])
            ->and($projects->list(RecordList::make())->paginate()->first()->attributes)->toBe([]);
    }
});

it('narrows API reads by target before loading options and falls back only for an excluded valid default', function (): void {
    $projects = Resource::make(Project::class)->attributes([Attribute::make('name'), Attribute::make('budget')->sortable()])->list(RecordList::make()
        ->filters([SelectFilter::make('cost')->attribute('budget')->options(static fn (): never => throw new LogicException)])
        ->defaultSort('budget', 'desc'));

    $api = Api::make()->only(['name']);
    expect($projects->paginateForApi($api)[0]->first()->attributes)->toBe(['name' => 'Oak'])
        ->and($projects->paginateForApi(Api::make()->only([]))[0]->pluck('key')->all())->toBe([1, 2, 3, 4, 5, 6, 8])
        ->and($projects->paginate()->first()->key)->toBe(8)
        ->and(static fn (): array => $projects->paginateForApi($api, sort: 'budget'))->toThrow(InvalidSelection::class)
        ->and(static fn (): array => $projects->paginateForApi($api, filters: ['cost' => 60]))->toThrow(InvalidSelection::class);

    $projects->list(RecordList::make()->only(['name'])->defaultSort('budget'));
    expect(static fn (): array => $projects->paginateForApi($api))->toThrow(InvalidArgumentException::class, 'Invalid default sort.');
});

it('keeps named sorts subject to attribute access and list restrictions', function (): void {
    $list = RecordList::make()
        ->sort('budget', query: static fn (Builder $query) => $query->orderByDesc('budget'))
        ->defaultSort('budget');
    $budget = Attribute::make('budget');
    $projects = Resource::make(Project::class)->attributes([$budget])->list($list);

    expect($projects->paginate(sort: 'budget')->first()->key)->toBe(8);

    $list->sorts([]);
    expect(static fn () => $projects->paginate(sort: 'budget'))->toThrow(InvalidSelection::class)
        ->and($projects->paginate()->first()->key)->toBe(8);

    $list->sorts(null);
    $budget->readable(false);
    expect(static fn (): array => $projects->paginateForApi(Api::make(), sort: 'budget'))->toThrow(InvalidSelection::class)
        ->and($projects->paginate()->first()->key)->toBe(1);

    $projects->attributes([Attribute::make('name'), $budget])->table(Table::make()->columns([TextColumn::make('name')]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();
    $read = ['component' => 'projects', 'method' => 'getRecords'];
    $this->postJson('/admin/overview', $read)->assertOk()->assertJsonMissingPath('result.sorts')->assertJsonPath('result.records.0.key', '1');
    $this->postJson('/admin/overview', [...$read, 'arguments' => ['sort' => 'budget']])->assertUnprocessable();
});

it('inherits the resource empty state and lets each mounted table replace it', function (): void {
    $projects = new class(Project::class) extends Resource
    {
        public int $calls = 0;

        public function configureTable(Table $table): Table
        {
            $this->calls++;

            return $table;
        }
    };
    $projects->table(Table::make()
        ->columns([TextColumn::make('name')])
        ->emptyStateHeading('No projects')
        ->emptyState(static fn (EmptyState $default): EmptyState => $default->description('Create a project.')));

    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([
        $projects->getTable()->emptyStateHeading('No matches'),
        $projects->getTable()->key('fixed')->emptyState(Text::make('Try again.')),
        $projects->getTable()->key('dynamic')->emptyState(static fn (Table $table): Text => Text::make($table->getKey())),
        $projects->getTable()->key('original')->emptyState(Text::make('Unused'))->emptyState(null),
    ])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.heading', 'No matches')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.description', 'Create a project.')
        ->assertJsonPath('props.page.schema.1.schema.0.schema.0.props.content', 'Try again.')
        ->assertJsonPath('props.page.schema.2.schema.0.schema.0.props.content', 'dynamic')
        ->assertJsonPath('props.page.schema.3.schema.0.schema.0.props.heading', 'No projects');
    expect($projects->calls)->toBe(8);
});

it('can disable an inherited `recordUrl()` on one table without disabling its siblings', function (): void {
    $projects = Resource::make(Project::class)->table(Table::make()->columns([TextColumn::make('name')])->recordUrl('/projects'));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([
        $projects->getTable()->key('summary')->recordUrl(null),
        $projects->getTable(),
    ])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.hasRecordUrl', false)
        ->assertJsonPath('props.page.schema.1.props.hasRecordUrl', true);
    $open = ['method' => 'openRecord', 'arguments' => ['key' => '1']];
    $this->postJson('/admin/overview', ['component' => 'summary', ...$open])->assertNotFound();
    $this->postJson('/admin/overview', ['component' => 'projects', ...$open])->assertOk()->assertJsonPath('result', '/projects');
});

it('reads a resource table through the resource registered on the panel', function (): void {
    $registered = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->list(RecordList::make()->defaultGroup('status')->paginated([2]))
        ->table(Table::make()->columns([TextColumn::make('name')]));
    $unregistered = Resource::make(Project::class)->table(Table::make()->columns([TextColumn::make('name')]));
    Panel::make('admin')->resources([$registered])->pages([Page::make('overview')->content([$unregistered->getTable()])])->register();
    $restricted = Project::query()->where('organization_id', 7)->count();

    expect($restricted)->toBeGreaterThan(0)->toBeLessThan(Project::query()->count());
    $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['page' => 1]])
        ->assertOk()->assertJsonPath('result.total', $restricted)
        ->assertJsonPath('result.perPage', 2)
        ->assertJsonPath('result.grouping', 'status');
});

it('rejects a standalone list when the table query resolves to a resource', function (): void {
    $resource = Resource::make(Project::class)->table(Table::make()->columns([TextColumn::make('name')]));
    $table = Table::make()
        ->query(static fn (): Resource => $resource)
        ->list(RecordList::make()->defaultGroup('status'))
        ->columns([TextColumn::make('name')]);
    Panel::make('admin')->resources([$resource])->pages([Page::make('overview')->content([$table])])->register();

    $this->withoutExceptionHandling();
    expect(fn () => $this->get('/admin/overview', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, 'Define the list on the resource.');
});

it('rejects a resource table when the panel registers another resource under its slug', function (): void {
    Panel::make('admin')->resources([Resource::make(Project::class)->table(Table::make()->columns([TextColumn::make('name')]))])
        ->pages([Page::make('overview')->content([ProjectResource::make(Project::class)->table(Table::make()->columns([TextColumn::make('name')]))->getTable()])])->register();

    $this->withoutExceptionHandling();
    expect(fn () => $this->get('/admin/overview', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, "The panel's [projects] resource isn't the resource this table belongs to.");
});

it('looks up a registered resource by its class', function (): void {
    $active = ActiveProjectResource::make();
    $panel = Panel::make('staff')->resources([$active, Resource::make(ProjectBrief::class)]);

    expect($panel->getResource(ActiveProjectResource::class))->toBe($active)
        ->and(static fn (): Resource => $panel->getResource(ProjectResource::class))
        ->toThrow(LogicException::class, 'needs exactly one resource of class');
});

it('supports `onlyTrashed()` in a search on a table that includes archived records', function (): void {
    DB::statement('alter table projects add column deleted_at datetime');
    DB::table('projects')->whereIn('id', [1, 2])->update(['deleted_at' => '2025-01-01']);
    $table = Table::make()
        ->query(ArchivableProject::withTrashed()->where('organization_id', 7))
        ->columns([TextColumn::make('status')->searchable(query: static fn (Builder $query, string $search) => $query->onlyTrashed()->where('status', $search))]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();

    $this->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords', 'arguments' => ['search' => 'open']])
        ->assertOk()->assertJsonPath('result.total', 1)->assertJsonPath('result.records.0.key', '1');
});

it('filters, sorts and pages a standalone `query()` without mutating the builder', function (bool $dynamic): void {
    $query = Project::query()->where('organization_id', 7)->orderBy('budget');
    $list = RecordList::make()->groups(['status', 'active']);
    $table = Table::make()
        ->records(static fn (): array => [])->records(null)
        ->query($dynamic ? static fn (Table $table): Builder => $query : $query);

    if ($dynamic) {
        $table->list($list);
    }
    $table
        ->columns([TextColumn::make('name')->sortable()->searchable(isIndividual: true), TextColumn::make('status')->sortable(['status', 'budget'])->searchable(), TextColumn::make('organization_id')])
        ->sort('status_then_name', query: static fn (Builder $query, string $direction) => $query->orderBy('status', $direction)->orderBy('name', $direction))
        ->searchable(['budget', static fn (Builder $query, string $search) => is_numeric($search) ? $query->whereKey($search) : $query])
        ->filters([
            TextFilter::make('status'),
            Filter::make('activeOnly')->label('Active only')->toggle()
                ->baseQuery(static fn (Builder $query) => $query->where('active', true)),
            Filter::make('cost')->form([TextInput::make('from')->integer(), TextInput::make('until')->integer()])
                ->query(static fn (Builder $query, array $data) => $query
                    ->when(filled($data['from']), static fn (Builder $query) => $query->where('budget', '>=', $data['from']))
                    ->when(filled($data['until']), static fn (Builder $query) => $query->where('budget', '<=', $data['until'])))
                ->indicateUsing(static fn (array $data): array => [
                    'from' => filled($data['from']) ? 'From ' . $data['from'] : null,
                    'until' => filled($data['until']) ? Indicator::make('Until ' . $data['until'])->removable(false) : null,
                ]),
            QueryBuilder::make()->maxRules(3)->maxNestingDepth(2)->constraints([
                TextConstraint::make('name')->nullable(),
                TextConstraint::make('status'),
            ]),
        ])
        ->defaultSort('name')->paginated([2, 5])
        ->recordUrl(static fn (Record $record): string => '/projects/' . $record->key);

    if (! $dynamic) {
        $table->list($list);
    }
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();

    $cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/query-table.json'), flags: JSON_THROW_ON_ERROR);
    $searches = json_decode(file_get_contents(__DIR__ . '/../../../conformance/list-search.json'), flags: JSON_THROW_ON_ERROR);

    foreach ([...$cases, ...$searches] as $fixture) {
        $case = (array) $fixture;
        $table->paginationMode(match ($fixture->mode ?? null) {
            'simple' => PaginationMode::Simple,
            'cursor' => PaginationMode::Cursor,
            default => PaginationMode::Default,
        });
        $response = $this->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords', 'arguments' => $fixture->arguments]);
        $response->assertStatus($case['status'] ?? (isset($case['errorField']) ? 422 : 200));

        if (isset($case['errorField'])) {
            $response->assertJsonValidationErrors($case['errorField']);
        }

        if (isset($case['keys'])) {
            $response->assertJsonCount(2, 'result.columns');

            foreach (['total', 'hasMore', 'previousCursor', 'nextCursor'] as $field) {
                if (array_key_exists($field, $case)) {
                    $response->assertJsonPath("result.{$field}", $case[$field]);
                } else {
                    $response->assertJsonMissingPath("result.{$field}");
                }
            }

            if (($fixture->mode ?? null) === 'cursor') {
                $response->assertJsonMissingPath('result.page')->assertJsonMissingPath('result.sorts')->assertJsonPath('result.columns.1.sortable', false);
            } else {
                $response->assertJsonPath('result.sorts', [['name' => 'status_then_name', 'label' => 'Status then name']]);
            }
            expect($response->json('result.records.*.key'))->toBe($case['keys']);

            if (isset($fixture->arguments->filters->queryBuilder)) {
                $applied = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR)->result->appliedFilters;
                $this->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords', 'arguments' => ['filters' => $applied]])
                    ->assertOk()->assertJsonPath('result.total', $case['total']);
            }
        }

        if (isset($case['indicators'])) {
            expect($response->json('result.filterIndicators.*.label'))->toBe($case['indicators']);
        }

        if (isset($fixture->arguments->filters->cost->from, $case['indicators'])) {
            $response->assertJsonPath('result.filterIndicators.1.removeField', 'from')
                ->assertJsonPath('result.filterIndicators.2.removable', false);
        }
    }

    expect($query->pluck('id')->all())->toBe([6, 4, 5, 3, 1, 8]);
    $open = ['component' => 'table', 'method' => 'openRecord', 'arguments' => ['key' => '6']];
    $this->postJson('/admin/overview', $open)->assertOk()->assertJsonPath('result', '/projects/6');
    DB::table('projects')->where('id', 6)->update(['organization_id' => 9]);
    $this->postJson('/admin/overview', $open)->assertNotFound();
})->with([false, true]);

it('infers text constraints and distinguishes blank values from zero and literal wildcards', function (): void {
    foreach ([1 => null, 2 => '', 3 => '0', 4 => 'Save 20%!_'] as $id => $name) {
        DB::table('projects')->where('id', $id)->update(['name' => $name]);
    }

    $projects = Resource::make(Project::class)->table(Table::make()
        ->columns([TextColumn::make('name'), TextColumn::make('budget')])
        ->filters([QueryBuilder::make()]));
    $matching = static fn (string $operator, array $settings = []): array => $projects->paginate(filters: [
        'queryBuilder' => ['boolean' => 'and', 'rules' => [['constraint' => 'name', 'operator' => $operator, 'settings' => $settings]]],
    ])->pluck('key')->all();

    expect($matching('isFilled.inverse'))->toBe([1, 2])
        ->and($matching('isFilled'))->toBe([3, 4, 5, 6, 8])
        ->and($matching('equals', ['text' => '0']))->toBe([3])
        ->and($matching('contains', ['text' => ' %!_ ']))->toBe([4])
        ->and(static fn (): array => $matching('contains', ['text' => str_repeat('%', 25_000)]))->toThrow(InvalidSelection::class)
        ->and(static fn (): array => $matching('contains', ['text' => '  ']))->toThrow(InvalidSelection::class);
});

it('validates text patterns even with a custom operator form', function (): void {
    $projects = Resource::make(Project::class)->attributes([Attribute::make('name')])
        ->list(RecordList::make()->filters([QueryBuilder::make()->constraints([
            TextConstraint::make('name')->operators([ContainsOperator::make()->form([TextInput::make('text')->trim()])]),
        ])]));

    foreach ([[], ['text' => ['Oak']], ['text' => "Oak\0"], ['text' => str_repeat('%', 25_000)]] as $settings) {
        expect(static fn () => $projects->paginate(filters: ['queryBuilder' => ['boolean' => 'or', 'rules' => [
            ['constraint' => 'name', 'operator' => 'contains', 'settings' => $settings],
        ]]]))->toThrow(InvalidSelection::class);
    }
});

it('keeps an inherited query builder override local to its named list', function (): void {
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('name')])
        ->list(RecordList::make()->filters([QueryBuilder::make()->constraints([TextConstraint::make('name')->nullable()])]))
        ->lists(['custom' => RecordList::make()->filters(static function (array $filters): array {
            $filters[0]->getConstraint('name')->nullable(false);
            $filters[0]->query(static fn (Builder $query, array $data) => $query->where('id', $data['rules'][0]['settings']['text']));

            return $filters;
        })]);
    $filters = ['queryBuilder' => ['boolean' => 'and', 'rules' => [
        ['constraint' => 'name', 'operator' => 'equals', 'settings' => ['text' => ' 4 ']],
    ]]];
    expect($projects->paginate(list: 'custom', filters: $filters)->pluck('key')->all())->toBe([4]);
    $filters['queryBuilder']['rules'][0] = ['constraint' => 'name', 'operator' => 'isFilled'];
    expect(static fn () => $projects->paginate(list: 'custom', filters: $filters))->toThrow(InvalidSelection::class)
        ->and($projects->paginate(filters: $filters)->total())->toBe(7);
});

it('applies custom operators within each branch and restricts API rules to their resolved target', function (): void {
    DB::statement('create table tasks (project_id integer)');
    DB::table('tasks')->insert(['project_id' => 4]);
    $matches = Operator::make('matches')
        ->form([TextInput::make('value')->required()->trim()])
        ->query(static fn (Builder $query, string $column, bool $isInverse, array $settings) => (clone $query)
            ->where($column, $isInverse ? '!=' : '=', $settings['value']));
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->attributes([Attribute::make('name'), Attribute::make('status')])
        ->list(RecordList::make()
            ->filters([QueryBuilder::make()->constraints([
                TextConstraint::make('title')->attribute(static fn (): string => 'name')->operators([$matches]),
                Constraint::make('state')->attribute('status')->operators([$matches, Operator::make('hasTasks')
                    ->baseQuery(static function (Builder $query): void {
                        $query->join('tasks', 'tasks.project_id', '=', 'projects.id');
                    })]),
            ])]));
    $rules = ['boolean' => 'or', 'rules' => [
        ['constraint' => 'title', 'operator' => 'matches', 'settings' => ['value' => ' Ash ']],
        ['constraint' => 'state', 'operator' => 'matches.inverse', 'settings' => ['value' => 'open']],
    ]];

    $api = Api::make()->only(['name']);
    $read = static fn (array $rules) => $projects->paginateForApi($api, filters: ['queryBuilder' => json_encode($rules, JSON_THROW_ON_ERROR)])[0];
    expect($projects->paginate(filters: ['queryBuilder' => $rules])->pluck('key')->all())->toBe([4, 6])
        ->and(static fn () => $read($rules))->toThrow(InvalidSelection::class);
    $rules['rules'][1] = ['constraint' => 'state', 'operator' => 'hasTasks'];
    expect($projects->paginate(filters: ['queryBuilder' => $rules])->pluck('key')->all())->toBe([4, 6]);
    $projects->lists(['stream' => RecordList::make()->paginationMode(PaginationMode::Cursor)->paginated([1])]);
    $stream = static fn (?string $cursor = null) => $projects->paginate(list: 'stream', filters: ['queryBuilder' => $rules], cursor: $cursor);
    $first = $stream();
    expect($first->pluck('key')->all())->toBe([4])
        ->and($stream($first->nextCursor()->encode())->pluck('key')->all())->toBe([6]);
    array_pop($rules['rules']);
    expect($read($rules)->pluck('key')->all())->toBe([6]);
    expect(static fn () => $read(['boolean' => 'or', 'rules' => (object) $rules['rules']]))->toThrow(InvalidSelection::class);
    $rules['rules'][0] = ['constraint' => 'title', 'operator' => 'contains', 'settings' => ['text' => 'Ash']];
    expect(static fn () => $read($rules))->toThrow(InvalidSelection::class);
});

it('rechecks the cursor page on open and recovers when its records disappear', function (): void {
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->table(Table::make()->columns([TextColumn::make('name')])->paginated([2])
            ->paginationMode(PaginationMode::Cursor)->recordUrl(static fn (Record $record): string => '/projects/' . $record->key));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();
    $read = fn (array $arguments = []) => $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => (object) $arguments]);
    $cursor = $read()->assertOk()->assertJsonMissingPath('result.page')->json('result.nextCursor');
    $read(['cursor' => $cursor])->assertOk()->assertJsonPath('result.records.0.key', '4')->assertJsonPath('result.cursor', $cursor);
    $open = fn (string $key) => $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'openRecord', 'arguments' => ['cursor' => $cursor, 'key' => $key]]);
    $open('4')->assertOk()->assertJsonPath('result', '/projects/4');
    $open('1')->assertNotFound();
    DB::table('projects')->where('id', '>=', 4)->delete();
    $read(['cursor' => $cursor])->assertOk()->assertJsonPath('result.records.0.key', '1')
        ->assertJsonMissingPath('result.cursor')->assertJsonMissingPath('result.total')->assertJsonPath('result.nextCursor', null);
});

it('embeds only the authenticated default table without requiring a page and rechecks access', function (): void {
    $allowed = true;
    $projects = Resource::make(Project::class)
        ->authorizeResourceUsing(static function () use (&$allowed): bool {
            return $allowed;
        })
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->table(Table::make()->columns([TextColumn::make('name')->sortable(), TextColumn::make('status')])
            ->filters([TextFilter::make('status')])->paginated([2, 5])->embeddable(false)->embeddable());
    Panel::make('embed')->pages([])->resources([
        $projects,
        Resource::make(Project::class)->slug('private')->table(Table::make()->columns([TextColumn::make('name')])->embeddable(false)),
        Resource::make(Project::class)->slug('unconfigured'),
    ])->register();

    $url = '/embed/_schemas/resources/projects';
    $read = ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['sort' => 'name', 'direction' => 'desc', 'filters' => ['status' => 'open']]];
    $this->getJson($url)->assertUnauthorized();
    $this->postJson($url, $read)->assertUnauthorized();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->getJson($url)->assertOk()->assertJsonPath('methodsUrl', $url)->assertJsonCount(1, 'schema')->assertJsonPath('schema.0.type', 'table');
    $this->postJson($url, $read)->assertOk()->assertJsonPath('result.records.0.key', '8')->assertJsonPath('result.total', 5);
    $this->getJson($url . '?list=active')->assertUnprocessable();
    $this->getJson('/embed/_schemas/resources/private')->assertNotFound();
    $this->getJson('/embed/_schemas/resources/unconfigured')->assertNotFound();
    $allowed = false;
    $this->postJson($url, $read)->assertForbidden();
    $this->getJson($url)->assertForbidden();
});

it('resolves `recordActions()` against the current named list, page and policies', function (): void {
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->authorizeRecordUsing(static fn (Project $record): bool => $record->status !== 'closed')
        ->table(Table::make()->columns([TextColumn::make('name')->searchable(isIndividual: true)])->paginated([2])
            ->recordActions([Action::make('inspect')
                ->authorize(static fn (Project $record): bool => $record->budget > 20)
                ->action(static fn (Project $record, array $arguments): array => [$record->name, $record->organization_id, $arguments])])
            ->recordAction(static fn (Project $record): ?string => $record->active ? 'inspect' : null))
        ->lists(['active' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))]);

    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTableForList('active')])])->register();
    $table = 'projects:active';
    $this->postJson('/admin/overview', ['component' => $table, 'method' => 'getRecords'])->assertOk()
        ->assertJsonPath('result.records.0.recordAction', 'projects:active.recordActions-31.inspect')
        ->assertJsonMissingPath('result.records.1.recordActions');
    $run = fn (string $key, array $search = []) => $this->postJson('/admin/overview', [
        'component' => $table . '.recordActions-' . bin2hex($key) . '.inspect', 'method' => 'action',
        'table' => ['component' => $table, 'key' => $key] + $search, 'arguments' => ['key' => '2'],
    ]);
    DB::table('projects')->where('id', 1)->update(['name' => 'New']);
    $run('1', ['search' => 'Old'])->assertNotFound();
    $run('1', ['search' => 'New', 'columnSearches' => ['name' => 'Old']])->assertNotFound();
    $run('1')->assertOk()->assertJsonPath('result', ['New', 7, ['key' => '2']]);

    foreach (['2', '3', '4', '5'] as $key) {
        $run($key)->assertNotFound();
    }
    DB::table('projects')->where('id', 1)->update(['budget' => 10]);
    $run('1')->assertNotFound();
    DB::table('projects')->where('id', 1)->update(['budget' => 60, 'active' => false]);
    $run('1')->assertNotFound();
});

it('restores default filters on a model-backed table after clearing them', function (): void {
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->table(Table::make()->columns([TextColumn::make('name'), TextColumn::make('status')])
            ->filters([SelectFilter::make('status')->options(['open' => 'Open', 'closed' => 'Closed'])->default('closed')]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();

    page($this, '/admin/overview')
        ->assertCountTableRecords(1)->assertCanSeeTableRecords([4])
        ->removeTableFilter('status')->assertCountTableRecords(6)
        ->resetTableFilters()->assertCountTableRecords(1)->assertCanSeeTableRecords([4]);
});

it('mounts a named list, shares its controls and rechecks the selected key on every open', function (): void {
    $calls = 0;
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->authorizeRecordUsing(static fn (Project $record): bool => $record->status !== 'closed')
        ->table(Table::make()->columns([
            TextColumn::make('name')->sortable()->formatStateUsing(static fn (string $state): string => strtoupper($state)),
            TextColumn::make('status'),
            TextColumn::make('summary')->state(static fn (Record $record): string => implode(':', $record->attributes)),
        ])->filters([SelectFilter::make('status')->options(static function () use (&$calls): array {
            $calls++;

            return ['open' => 'Open', 'closed' => 'Closed'];
        })])->paginated([2, 5])->recordUrl(static fn (Record $project): string => '/projects/' . $project->key))
        ->lists(['active' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))]);

    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTableForList('active')])])->register();
    $read = ['component' => 'projects:active', 'method' => 'getRecords'];
    $arguments = ['sort' => 'name', 'direction' => 'desc', 'filters' => ['status' => 'open']];
    $this->postJson('/admin/overview', $read + ['arguments' => $arguments])->assertOk()
        ->assertJsonPath('result.records.0.key', '8')->assertJsonPath('result.records.1.key', '5')
        ->assertJsonPath('result.records.1.cells.0.props.state', 'OAK')
        ->assertJsonPath('result.records.1.cells.2.props.state', 'Oak:open')
        ->assertJsonPath('result.total', 4)->assertJsonPath('result.filters.0.type', 'select')
        ->assertJsonPath('result.paginationPageOptions', [2, 5]);
    expect($calls)->toBe(1);
    $this->postJson('/admin/overview', $read + ['arguments' => ['page' => 10]])->assertOk()
        ->assertJsonPath('result.page', 3)->assertJsonCount(1, 'result.records')->assertJsonPath('result.columns.0.sortable', true);
    $this->postJson('/admin/overview', $read + ['arguments' => ['filters' => ['status' => 'bad']]])->assertUnprocessable();

    $open = fn (string $key, array $options = []) => $this->postJson('/admin/overview', ['component' => 'projects:active', 'method' => 'openRecord', 'arguments' => ['key' => $key, ...$options]]);
    $open('5', $arguments)->assertOk()->assertJsonPath('result', '/projects/5');
    $open('1', $arguments)->assertNotFound();
    $before = $calls;
    $open('4')->assertOk()->assertJsonPath('result', '/projects/4');
    expect($calls)->toBe($before);
    DB::table('projects')->where('id', 5)->update(['active' => false]);
    $open('5', $arguments)->assertNotFound();
    $projects->authorizeResourceUsing(static fn (): bool => false);
    $open('8', $arguments)->assertForbidden();
});

it('keys named list tables by slug and list name, and names the plural model label in their empty state', function (): void {
    $projects = Resource::make(Project::class)
        ->pluralModelLabel('initiatives')
        ->table(Table::make()->columns([TextColumn::make('name')]))
        ->list(RecordList::make())
        ->lists([
            'open' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('status', 'open')),
            'closed' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('status', 'closed')),
        ]);

    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([
        $projects->getTable(),
        $projects->getTableForList('open'),
        $projects->getTableForList('closed'),
        $projects->getTableForList('open')->key('mine'),
    ])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.key', 'projects')
        ->assertJsonPath('props.page.schema.1.key', 'projects:open')
        ->assertJsonPath('props.page.schema.2.key', 'projects:closed')
        ->assertJsonPath('props.page.schema.3.key', 'mine')
        ->assertJsonPath('props.page.schema.1.schema.0.schema.0.props.heading', 'No initiatives');

    foreach (['open', 'closed'] as $status) {
        $this->postJson('/admin/overview', ['component' => "projects:{$status}", 'method' => 'getRecords'])->assertOk()
            ->assertJsonPath('result.total', Project::query()->where('status', $status)->count());
    }

    $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords'])->assertOk()
        ->assertJsonPath('result.total', Project::query()->count());

    $explicit = Resource::make(Project::class)->table(Table::make()->key('table'))->lists(['open' => RecordList::make()]);
    expect($explicit->getTableForList('open')->getKey())->toBe('table')
        ->and($explicit->getTable()->getKey())->toBe('table');
});

it('configures a fresh default list for each read without changing the supplied list', function (): void {
    $list = RecordList::make()->paginated([2])->filters([TextFilter::make('match')->attribute('status')]);
    $projects = new class(Project::class) extends Resource
    {
        public int $calls = 0;

        public function configureList(RecordList $list): RecordList
        {
            $list->getFilters()[0]->attribute('name');

            return $list->modifyQueryUsing(function (Builder $query): void {
                $this->calls++;
                $query->where('active', true);
            });
        }
    };
    $projects->attributes([Attribute::make('name')])->list($list)->lists(['summary' => RecordList::make()]);

    expect($projects->paginate(filters: ['match' => 'Elm'])->total())->toBe(0)
        ->and($projects->paginate(list: 'summary', filters: ['match' => 'Oak'])->pluck('key')->all())->toBe([1, 5])
        ->and($projects->calls)->toBe(2)
        ->and($list->getFilters()[0]->getAttribute())->toBe('status');

    $table = Table::make()->paginated([2])->filters($list->getFilters());
    $projects->table($table)->list(RecordList::make());
    expect($projects->paginate(list: 'summary', filters: ['match' => 'Oak'])->pluck('key')->all())->toBe([1, 5])
        ->and($table->getListDefaults()->getFilters()[0]->getAttribute())->toBe('status');

    $resolved = $projects->getList();
    $copy = clone $resolved;
    $copy->getFilters()[0]->attribute('budget');
    expect($resolved->getFilters()[0]->getAttribute())->toBe('name');

    $projects->list(null);
    expect(static fn () => $projects->paginate())->toThrow(InvalidArgumentException::class)
        ->and($projects->paginate(list: 'summary')->total())->toBe(7);
});

it('allows `configureList()` to disable the default without removing named lists', function (): void {
    $projects = new class(Project::class) extends Resource
    {
        public function configureList(RecordList $list): ?RecordList
        {
            return null;
        }
    };
    $projects->lists(['summary' => RecordList::make()]);

    expect(static fn () => $projects->paginate())->toThrow(InvalidArgumentException::class)
        ->and($projects->paginate(list: 'summary')->total())->toBe(7);
});

it('keeps the registered slug and the same instance on both panels', function (): void {
    $projects = ProjectResource::make()->slug('work');
    $staff = Panel::make('staff')->resources([$projects]);
    $customer = Panel::make('customer')->resources([$projects]);

    expect(static fn () => $projects->slug(null))->toThrow(LogicException::class)
        ->and($staff->getResource('work'))->toBe($projects)
        ->and($customer->getResource('work')->getSlug())->toBe('work');
});

it('checks `viewAny()` before either read and retains the original denial', function (): void {
    $policy = new class
    {
        public function viewAny(GenericUser $user): Response
        {
            return $user->manager ? Response::allow() : Response::denyWithStatus(403, 'Managers only.');
        }
    };
    Gate::policy(Project::class, $policy::class);
    $this->actingAs(new GenericUser(['id' => 1, 'manager' => false]));
    $projects = ProjectResource::make()->authorizeResourceUsing(static fn (): bool => true);
    DB::enableQueryLog();

    expect($projects->canViewAny())->toBeFalse()
        ->and($projects->find(1))->toBeNull()
        ->and(static fn () => $projects->paginate(list: 'unknown'))->toThrow(AuthorizationException::class, 'Managers only.')
        ->and(DB::getQueryLog())->toBeEmpty();

    $this->actingAs(new GenericUser(['id' => 2, 'manager' => true]));
    expect($projects->find(1)->key)->toBe(1)
        ->and($projects->paginate()->total())->toBe(7);

    $projects->authorizeResourceUsing(static fn (): Response => Response::denyAsNotFound());
    expect($projects->getViewAnyAuthorizationResponse()->status())->toBe(404)
        ->and(static fn () => $projects->authorizeViewAny())->toThrow(AuthorizationException::class);
});

it('preserves the current user’s `view` policy response and only narrows access with a callback', function (): void {
    $policy = new class
    {
        public function view(GenericUser $user, Project $project): Response
        {
            return $user->manager || ($project->status === 'open')
                ? Response::allow()
                : Response::denyAsNotFound('Project unavailable.', 'closed');
        }
    };
    Gate::policy(Project::class, $policy::class);
    $this->actingAs(new GenericUser(['id' => 1, 'manager' => false]));
    $projects = ProjectResource::make();
    $closed = Project::findOrFail(4);

    expect($projects->find(4))->toBeNull()
        ->and($projects->find(1)->key)->toBe(1)
        ->and($projects->canView($closed))->toBeFalse()
        ->and($projects->getViewAuthorizationResponse($closed)->code())->toBe('closed')
        ->and(static fn () => $projects->authorizeView($closed))->toThrow(function (AuthorizationException $exception): void {
            expect($exception->status())->toBe(404)
                ->and($exception->getMessage())->toBe('Project unavailable.');
        });

    $projects->authorizeRecordUsing(static fn (): bool => true);
    expect($projects->find(4))->toBeNull();

    $this->actingAs(new GenericUser(['id' => 2, 'manager' => true]));
    expect($projects->find(4)->key)->toBe(4);

    $denial = Response::deny('Staff only.');
    $projects->authorizeRecordUsing(static fn (): Response => $denial);
    expect($projects->getViewAuthorizationResponse($closed))->toBe($denial)
        ->and($projects->find(4))->toBeNull();
});

it('allows a missing `delete` policy or method but preserves gate and policy denials', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $projects = ProjectResource::make();
    $open = Project::findOrFail(1);
    $closed = Project::findOrFail(4);

    expect($projects->canDelete($open))->toBeTrue();

    Gate::policy(Project::class, (new class {})::class);
    Gate::before(static fn (GenericUser $user, string $ability, array $arguments): ?Response => ($ability === 'delete' && $arguments[0]->is($closed)) ? Response::denyAsNotFound() : null);

    expect($projects->canDelete($open))->toBeTrue()
        ->and($projects->getDeleteAuthorizationResponse($closed)->status())->toBe(404);

    Gate::policy(Project::class, (new class
    {
        public function delete(GenericUser $user, Project $project): Response
        {
            return $user->id === 1 ? Response::denyWithStatus(409, 'Project in use.') : Response::allow();
        }
    })::class);

    $projects->authorizeDeleteUsing(static fn (): bool => true);
    expect(static fn () => $projects->authorizeDelete($open))->toThrow(function (AuthorizationException $exception): void {
        expect($exception->status())->toBe(409)
            ->and($exception->getMessage())->toBe('Project in use.');
    });

    $this->actingAs(new GenericUser(['id' => 2]));
    $projects->authorizeDeleteUsing(static fn (Project $record): bool => $record->status !== 'open');
    expect($projects->canDelete($open))->toBeFalse();
});

it('allows a missing `create` method but cannot widen a gate denial with `authorizeCreateUsing()`', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    Gate::policy(Project::class, (new class {})::class);
    $projects = ProjectResource::make();
    expect($projects->canCreate())->toBeTrue();

    $denial = Response::denyAsNotFound('Creation disabled.');
    Gate::before(static fn (GenericUser $user, string $ability): ?Response => $ability === 'create' ? $denial : null);
    $projects->authorizeCreateUsing(static fn (): bool => true);

    expect($projects->getCreateAuthorizationResponse())->toBe($denial)
        ->and($projects->canCreate())->toBeFalse()
        ->and(fn () => $projects->authorizeCreate())->toThrow(AuthorizationException::class, 'Creation disabled.');
});

it('honors `Gate::before()` without a `view` method and leaves other gate checks alone', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    Gate::policy(Project::class, (new class {})::class);
    Gate::before(static fn (GenericUser $user, string $ability, array $arguments): ?Response => ($ability === 'view' && $arguments[0]->status === 'closed') ? Response::denyAsNotFound() : null);
    $evaluations = 0;
    Gate::after(static function () use (&$evaluations): void {
        $evaluations++;
    });

    $projects = ProjectResource::make();
    expect($projects->find(1)->key)->toBe(1)
        ->and($projects->find(4))->toBeNull()
        ->and($projects->getViewAuthorizationResponse(Project::findOrFail(4))->status())->toBe(404)
        ->and($evaluations)->toBe(0)
        ->and(Gate::allows('view', Project::findOrFail(1)))->toBeFalse()
        ->and($evaluations)->toBe(1);
});

it('keeps a gate’s configured denial and handles thrown authorization decisions without a policy', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $denial = Response::denyAsNotFound('Unavailable');
    Gate::defaultDenialResponse($denial);
    Gate::before(static fn (GenericUser $user): bool => match ($user->id) {
        1 => false,
        2 => throw new AuthorizationException('Blocked')->asNotFound(),
        default => throw new LogicException('Check failed'),
    });
    $projects = ProjectResource::make();
    expect($projects->getViewAnyAuthorizationResponse())->toBe($denial);

    $this->actingAs(new GenericUser(['id' => 2]));
    expect($projects->find(1))->toBeNull()
        ->and($projects->getViewAnyAuthorizationResponse()->status())->toBe(404)
        ->and(static fn () => $projects->paginate())->toThrow(AuthorizationException::class, 'Blocked');

    $this->actingAs(new GenericUser(['id' => 3]));
    expect(static fn (): ?Record => $projects->find(1))->toThrow(LogicException::class, 'Check failed');
});

it('uses the model key for lookup and ordering and checks policy responses independently', function (): void {
    DB::statement('create table project_briefs (code text primary key, published boolean, summary text)');
    DB::statement("insert into project_briefs values ('002', false, 'Draft'), ('001', false, null), ('003', true, 'Done')");
    $briefs = Resource::make(ProjectBrief::class)
        ->slug('briefs')
        ->attributes([Attribute::make('published'), Attribute::make('summary')])
        ->authorizeRecordUsing(static fn (ProjectBrief $brief): Response => $brief->published ? Response::allow() : Response::deny())
        ->list(RecordList::make()->filters([TextFilter::make('published')]));

    $resource = Panel::make('staff')->resources([$briefs])->getResource('briefs');
    $page = $resource->paginate(filters: ['published' => false]);

    expect($page->pluck('attributes.summary', 'key')->all())->toBe(['001' => null, '002' => 'Draft'])
        ->and($page->getCollection()->only([0])->first()->key)->toBe('001')
        ->and($resource->find('002'))->toBeNull()
        ->and($resource->find('003')->key)->toBe('003');
});

it('checks the current user and the verified organization on every read', function (): void {
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->whereKey([1, 2, 3]))
        ->modifyQueryUsing(static fn (GenericUser $user, Builder $query) => $query->where('organization_id', request()->attributes->get('organization')))
        ->authorizeRecordUsing(static fn (): bool => false)
        ->authorizeRecordUsing(static fn (Project $record): bool => $record->active === 1)
        ->attributes(static fn (Panel $panel, #[CurrentUser] GenericUser $viewer): array => [Attribute::make($viewer->manager ? 'budget' : 'name')]);

    app()->instance(Panel::class, Panel::make('staff'));
    expect(static fn () => $projects->paginate())->toThrow(AuthenticationException::class);

    $this->actingAs(new GenericUser(['id' => 1, 'manager' => false]));
    request()->attributes->set('organization', 7);
    expect($projects->find(1)->attributes)->toBe(['name' => 'Oak'])
        ->and($projects->find(2))->toBeNull()
        ->and($projects->find(3))->toBeNull()
        ->and($projects->find(5))->toBeNull()
        ->and($projects->paginate()->pluck('key')->all())->toBe([1, 3]);

    $this->actingAs(new GenericUser(['id' => 2, 'manager' => true]));
    request()->attributes->set('organization', 9);
    expect($projects->find(1))->toBeNull()
        ->and($projects->paginate()->pluck('key')->all())->toBe([2])
        ->and($projects->paginate()->first()->attributes)->toHaveKey('budget');
});

it('resolves the same Laravel user for page and resource callbacks, including guests', function (): void {
    $projects = ProjectResource::make()
        ->attributes([Attribute::make('budget')->readable(static fn (?GenericUser $user): bool => $user?->manager ?? false)]);
    $summary = Page::make('summary')->content([
        Text::make(static fn (#[CurrentUser] ?GenericUser $user): string => ($user?->name ?? 'Guest') . ': ' . ($projects->find(1)->attributes['budget'] ?? 'hidden')),
    ]);
    Panel::make('staff')
        ->resources([$projects])
        ->pages([$summary])
        ->register();
    Panel::make('management')
        ->canAccessPanel(static fn (GenericUser $user): bool => $user->manager)
        ->resources([$projects])
        ->pages([$summary])
        ->register();

    $this->get('/staff/summary', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', 'Guest: hidden');
    $this->get('/management/summary')->assertUnauthorized();

    Auth::resolveUsersUsing(static fn (?string $guard): ?GenericUser => $guard === null ? new GenericUser(['name' => 'Ana', 'manager' => true]) : null);
    $this->get('/staff/summary', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', 'Ana: 60');
    $this->get('/management/summary', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', 'Ana: 60');

    Auth::resolveUsersUsing(static fn (): GenericUser => new GenericUser(['name' => 'Ana', 'manager' => false]));
    $this->get('/management/summary')->assertForbidden();
});

it('distinguishes the caller from a record of the same type', function (): void {
    $this->actingAs(ProjectMember::findOrFail(1));
    $members = Resource::make(ProjectMember::class)
        ->authorizeRecordUsing(static fn (ProjectMember $record, ProjectMember $user): bool => $user->is($record));

    expect($members->find(1)->key)->toBe(1)
        ->and($members->find(2))->toBeNull();

    $members->authorizeRecordUsing(static fn (ProjectMember $actor, ProjectMember $record): bool => $actor->is($record));
    expect(static fn (): ?Record => $members->find(2))->toThrow(LogicException::class);

    $this->actingAs(new GenericUser(['id' => 2]));
    $members->authorizeRecordUsing(static fn (GenericUser $admin, ProjectMember $member): bool => $admin->id === $member->getKey());
    expect($members->find(1))->toBeNull()
        ->and($members->find(2)->key)->toBe(2);
});

it('reads the model columns when a scope joins a table and groups its raw alternatives', function (): void {
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::statement("insert into organizations values (7, 'Staff'), (9, 'Other')");
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query
            ->join('organizations', 'organizations.id', '=', 'projects.organization_id')
            ->whereRaw('projects.id = ? OR projects.id = ?', [3, 5]))
        ->attributes([Attribute::make('name')])
        ->list(RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true)));

    expect($projects->find(3)->key)->toBe(3)
        ->and($projects->find(3)->attributes)->toBe(['name' => 'Elm'])
        ->and($projects->find(2))->toBeNull()
        ->and($projects->paginate()->pluck('attributes.name', 'key')->all())->toBe([5 => 'Oak']);
});

it('counts each distinct project once when two memberships grant access', function (): void {
    $this->actingAs(new GenericUser(['id' => 1, 'tenant' => 7]));
    DB::statement('create table memberships (project_id integer, organization_id integer)');
    DB::statement('insert into memberships values (3, 7), (3, 7), (5, 9)');
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query, GenericUser $user) => $query
            ->join('memberships', 'memberships.project_id', '=', 'projects.id')
            ->where('memberships.organization_id', $user->tenant)
            ->distinct())
        ->list(RecordList::make()->paginated([1]));

    $page = $projects->paginate();

    expect($page->total())->toBe(1)
        ->and($page->lastPage())->toBe(1)
        ->and($page->pluck('key')->all())->toBe([3]);
});

it('keeps alternatives in the resource scope grouped beneath keys and list constraints', function (): void {
    $calls = 0;
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static function (Builder $query) use (&$calls): void {
            $calls++;
            $query->where('id', 1)->orWhere('id', 3)->orWhere('id', 5)->reorder('id', 'desc');
        })
        ->list(RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))->paginated([1]));

    expect($projects->find(2))->toBeNull();
    $page = $projects->paginate();

    expect($page->total())->toBe(2)
        ->and(array_column($page->items(), 'key'))->toBe([1])
        ->and($calls)->toBe(2);
});

it('rejects a resource limit that lookup or pagination would replace', function (): void {
    $projects = Resource::make(Project::class)->modifyQueryUsing(static fn (Builder $query) => $query->limit(0));

    expect(static fn (): ?Record => $projects->find(1))->toThrow(LogicException::class)
        ->and(static fn () => $projects->paginate())->toThrow(LogicException::class);
});

it('keeps named lists independent of default list availability and panel registration', function (): void {
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('name')])
        ->list(null)
        ->lists(['summary' => RecordList::make()->only(['name', 'budget'])]);
    $panel = Panel::make('staff')->resources([$projects])->resources([Resource::make(ProjectBrief::class)]);

    expect($panel->getResource('projects')->paginate(list: 'summary')->first()->attributes)->toBe(['name' => 'Oak'])
        ->and($projects->find(1, only: [])->attributes)->toBe([])
        ->and(static fn () => $projects->paginate())->toThrow(InvalidArgumentException::class)
        ->and(static fn (): Resource => $projects->lists(['' => RecordList::make()]))->toThrow(LogicException::class)
        ->and(static fn (): Panel => $panel->resources([$projects]))->toThrow(LogicException::class);
});

it('compares numeric status codes as text for either representation of a select option', function (): void {
    DB::table('projects')->where('id', 1)->update(['status' => '10']);
    DB::table('projects')->where('id', 2)->update(['status' => '010']);
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('status')])
        ->list(RecordList::make()->filters([SelectFilter::make('status')->options(['10' => 'Open'])]));

    foreach ([10, '10'] as $code) {
        $page = $projects->paginate(filters: ['status' => $code]);

        expect($page->total())->toBe(1)
            ->and($page->pluck('key')->all())->toBe([1]);
    }
});

it('uses the keys of enum and collection options without resolving unused options', function (): void {
    $filter = SelectFilter::make('status')->options(ProjectStatus::class);
    $projects = ProjectResource::make()->attributes([Attribute::make('status')])->list(RecordList::make()->filters([$filter]));
    expect($filter->getOptions())->toBe(['open' => 'In progress'])
        ->and($projects->paginate(filters: ['status' => 'open'])->total())->toBe(6);

    $filter->options(static fn () => collect(['closed' => 'Finished']));
    expect($projects->paginate(filters: ['status' => 'closed'])->pluck('key')->all())->toBe([4])
        ->and(static fn () => $projects->paginate(filters: ['status' => 'open']))->toThrow(InvalidArgumentException::class);

    $filter->options(static fn (): never => throw new LogicException('Unused options'));
    expect($projects->paginate()->total())->toBe(7);
});

it('requires positive integer page sizes and uses the first available size when 10 is missing', function (): void {
    $list = RecordList::make()->paginated([1 => 25, 2 => 50]);
    expect($list->getDefaultPaginationPageOption())->toBe(25)
        ->and(Resource::make(Project::class)->list($list)->paginate()->perPage())->toBe(25)
        ->and(static fn (): RecordList => $list->paginated(['all']))->toThrow(LogicException::class)
        ->and(static fn (): RecordList => $list->paginated([0]))->toThrow(LogicException::class);
});

it('resolves inherited pagination, sort and option settings once for the current caller', function (): void {
    $calls = 0;
    $defaults = RecordList::make()
        ->paginated([50])
        ->paginationPageOptions(static function (GenericUser $user) use (&$calls): array {
            $calls++;

            return $user->manager ? [10, 2] : [1, 3];
        })
        ->defaultPaginationPageOption(static fn (GenericUser $user): int => $user->manager ? 2 : 3)
        ->defaultSort(static fn (GenericUser $user): string => $user->manager ? 'budget' : 'name', static fn (GenericUser $user): string => $user->manager ? 'desc' : 'asc')
        ->filters([SelectFilter::make('status')->options(static fn (GenericUser $user): array => $user->manager ? ['closed' => 'Closed'] : ['open' => 'Open'])]);
    $projects = ProjectResource::make()
        ->attributes([Attribute::make('status'), Attribute::make('name'), Attribute::make('budget')])
        ->list($defaults)
        ->lists([
            'summary' => RecordList::make()->defaultPaginationPageOption(1)->defaultPaginationPageOption(null),
            'alphabetical' => RecordList::make()
                ->defaultSort('budget', static fn (): never => throw new LogicException('Replaced sort'))
                ->defaultSort('name'),
            'fixed' => RecordList::make()->defaultPaginationPageOption(1)->paginated([1]),
            'invalid' => RecordList::make()->paginated([5]),
        ]);

    $this->actingAs(new GenericUser(['id' => 1, 'manager' => true]));
    expect($projects->paginate(list: 'summary')->pluck('key')->all())->toBe([8, 2])
        ->and($calls)->toBe(1)
        ->and($projects->paginate(list: 'fixed')->perPage())->toBe(1)
        ->and($calls)->toBe(1)
        ->and($projects->paginate(list: 'alphabetical')->pluck('key')->all())->toBe([2, 6])
        ->and($projects->paginate(filters: ['status' => 'closed'])->total())->toBe(1)
        ->and(static fn () => $projects->paginate(list: 'invalid', perPage: 5))->toThrow(LogicException::class);

    $this->actingAs(new GenericUser(['id' => 2, 'manager' => false]));
    expect($projects->paginate(list: 'summary', filters: ['status' => 'open'])->pluck('key')->all())->toBe([2, 6, 3])
        ->and(static fn () => $projects->paginate(filters: ['status' => 'closed']))->toThrow(InvalidArgumentException::class);

    $defaults->defaultPaginationPageOption(null)->paginationPageOptions(null)->defaultSort(null);
    expect($projects->paginate()->perPage())->toBe(10);
});

it('restores inherited pagination when callbacks return `null`', function (): void {
    $projects = ProjectResource::make()
        ->list(RecordList::make()->paginated([2, 5])->defaultPaginationPageOption(5))
        ->lists(['summary' => RecordList::make()
            ->paginationPageOptions(static fn () => null)
            ->defaultPaginationPageOption(static fn () => null)]);

    expect($projects->paginate(list: 'summary')->perPage())->toBe(5)
        ->and(static fn () => $projects->paginate(list: 'summary', perPage: 10))->toThrow(InvalidArgumentException::class);
});

it('restricts selection before querying and replaces earlier list settings', function (): void {
    $list = RecordList::make()
        ->filters([TextFilter::make('budget')])
        ->sorts(['budget', 'name'])
        ->paginated([2, 10])
        ->defaultSort('name', 'desc')
        ->only(['name']);
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('name')->sortable(static fn (): never => throw new LogicException('Excluded sort evaluated.')), Attribute::make('budget')->sortable()])
        ->list($list);

    DB::enableQueryLog();
    expect(static fn () => $projects->paginate(sort: 'budget'))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate(filters: ['budget' => 0]))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate(page: 0))->toThrow(InvalidArgumentException::class)
        ->and(DB::getQueryLog())->toBeEmpty();

    expect($projects->paginate()->perPage())->toBe(10)
        ->and($projects->paginate(perPage: 2)->pluck('key')->all())->toBe([8, 5]);

    $list->only(null)->defaultSort(null)->sorts([]);
    expect($projects->paginate(filters: ['budget' => 0])->first()->attributes)->toBe(['name' => 'Ash', 'budget' => 0])
        ->and($projects->paginate(perPage: 2)->pluck('key')->all())->toBe([1, 2])
        ->and(static fn () => $projects->paginate(sort: 'name'))->toThrow(InvalidArgumentException::class);
});

it('keeps eager loads from `getEloquentQuery()` for policies and accessors', function (): void {
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::statement("insert into organizations values (7, 'North'), (9, 'South')");
    $projects = new class extends ProjectResource
    {
        protected ?string $model = Project::class;

        protected function getEloquentQuery(): Builder
        {
            return parent::getEloquentQuery()->with('organization');
        }
    };
    $projects->attributes([Attribute::make('organization_name')])
        ->authorizeRecordUsing(static fn (Project $project): bool => $project->relationLoaded('organization'));

    expect($projects->find(2)?->attributes)->toBe(['organization_name' => 'South']);

    DB::enableQueryLog();
    $page = $projects->paginate(perPage: 5);
    expect($page->pluck('attributes.organization_name')->all())->toBe(['North', 'South', 'North', 'North', 'North'])
        ->and(DB::getQueryLog())->toHaveCount(3);

    $projects->slug('projects')->globallySearchable()
        ->attributes([Attribute::make('name')->searchable(), Attribute::make('organization_name')])
        ->globalSearchResultDetails(['Organization' => 'organization_name'])
        ->pages(['view' => ResourcePage::route('/{record}')]);
    $panel = Panel::make('staff')->resources([$projects]);
    $panel->register();
    $this->get('/staff/dashboard', ['X-Inertia' => 'true'])->assertOk();
    DB::flushQueryLog();
    $results = $panel->getGlobalSearchResults('Oak')[0]['results'];
    expect($results)->toHaveCount(3)
        ->and($results[0]['details'])->toBe([['label' => 'Organization', 'value' => 'North']])
        ->and(DB::getQueryLog())->toHaveCount(2);
});

it('keeps model fields for policies and accessors alongside selected expressions', function (): void {
    $projects = new class extends ProjectResource
    {
        protected ?string $model = Project::class;

        protected function getEloquentQuery(): Builder
        {
            return parent::getEloquentQuery()->selectRaw('budget * ? as estimate', [2]);
        }
    };
    $projects->attributes([Attribute::make('label'), Attribute::make('estimate')])
        ->authorizeRecordUsing(static fn (Project $project): bool => $project->organization_id === 7);

    expect($projects->find(1)?->attributes)->toBe(['label' => 'Oak (open)', 'estimate' => 120])
        ->and($projects->find(2))->toBeNull()
        ->and($projects->paginate()->first()->key)->toBe(1);
});

it('keeps aliased selections in their original scope for lookups and lists', function (): void {
    Project::addGlobalScope('active', static fn (Builder $query) => $query
        ->from('projects as p')
        ->select('p.*')
        ->where('p.active', true));
    $projects = ProjectResource::make()
        ->attributes([Attribute::make('name')])
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7));

    expect($projects->find(1)?->attributes)->toBe(['name' => 'Oak'])
        ->and($projects->find(2))->toBeNull()
        ->and($projects->find(3))->toBeNull()
        ->and($projects->paginate()->pluck('key')->all())->toBe([1, 4, 5, 6, 8]);

    $projects->list(RecordList::make()->paginated([2])->paginationMode(PaginationMode::Cursor));
    $cursor = $projects->paginate()->nextCursor()->encode();
    expect($projects->paginate(cursor: $cursor)->pluck('key')->all())->toBe([5, 6]);

    $projects->globallySearchable()->globallySearchableAttributes(['name'])->pages(['view' => ResourcePage::route('/{record}')]);
    $panel = Panel::make('staff')->resources([$projects]);
    $panel->register();
    $this->get('/staff/dashboard', ['X-Inertia' => 'true'])->assertOk();
    expect(array_column($panel->getGlobalSearchResults('Oak')[0]['results'], 'url'))->toBe(['/staff/projects/1', '/staff/projects/5', '/staff/projects/8']);
});

it('avoids a trailing `order by` inside SQL Server derived selections', function (): void {
    $connection = DB::connection();
    $connection->setQueryGrammar(new SqlServerGrammar($connection));
    Project::addGlobalScope('active', static fn (Builder $query) => $query
        ->from('projects as p')
        ->select('p.*')
        ->where('p.active', true));

    $queries = $connection->pretend(static function (): void {
        $projects = ProjectResource::make();
        $projects->find(1);
        $projects->paginate();
    });

    expect($queries)->toHaveCount(2);

    foreach ($queries as $query) {
        expect($query['query'])->not->toMatch('/order by \[laravel_row\]\s*\)/i');
    }
});

it('uses joins from `baseQuery()` in grouped filter conditions', function (): void {
    DB::statement('create table tasks (id integer primary key, project_id integer)');
    DB::statement('insert into tasks values (7, 1), (8, 1), (9, 2)');
    $projects = ProjectResource::make()->list(RecordList::make()->filters([
        Filter::make('recent')
            ->baseQuery(static function (Builder $query): void {
                expect((clone $query)->exists())->toBeTrue();
                $query->join('tasks', 'tasks.project_id', '=', 'projects.id')
                    ->where('tasks.id', 9)->orWhere('tasks.id', 7);
            })
            ->query(static fn (Builder $query) => $query->where('tasks.id', '<', 9)),
    ]));

    expect($projects->paginate(filters: ['recent' => true])->pluck('key')->all())->toBe([1]);
});

it('keeps selected aggregates with their join and grouping for lookups and lists', function (): void {
    DB::statement('create table tasks (id integer primary key, project_id integer)');
    DB::statement('insert into tasks values (7, 1), (8, 1), (9, 2)');
    Project::addGlobalScope('tasks', static fn (Builder $query) => $query
        ->join('tasks', 'tasks.project_id', '=', 'projects.id')
        ->selectRaw('count(tasks.id) as tasks_count')
        ->groupBy('projects.id'));
    $projects = ProjectResource::make()
        ->attributes([Attribute::make('tasks_count')])
        ->list(RecordList::make()->filters([
            Filter::make('single')->baseQuery(static fn (Builder $query) => $query->whereKey(2)),
        ]))
        ->authorizeRecordUsing(static fn (Project $project): bool => $project->organization_id === 7);

    expect($projects->find(1)?->attributes)->toBe(['tasks_count' => 2])
        ->and($projects->find(2))->toBeNull();
    DB::enableQueryLog();
    $page = $projects->paginate();
    expect($page->total())->toBe(2)
        ->and($page->pluck('attributes.tasks_count', 'key')->all())->toBe([1 => 2, 2 => 1])
        ->and(DB::getQueryLog())->toHaveCount(2);

    expect($projects->paginate(filters: ['single' => true])->pluck('attributes.tasks_count', 'key')->all())->toBe([2 => 1]);
});

it('keeps bound `withCount()` selections when a scope matches a project twice', function (): void {
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::statement("insert into organizations values (7, 'North'), (9, 'South')");
    DB::statement('create table memberships (project_id integer)');
    DB::statement('insert into memberships values (1), (1), (2), (3)');
    Project::addGlobalScope('member', static fn (Builder $query) => $query
        ->join('memberships', 'memberships.project_id', '=', 'projects.id')
        ->where('projects.active', true)
        ->withCount(['organization' => static fn (Builder $query) => $query->where('name', 'North')]));
    $projects = ProjectResource::make()->attributes([Attribute::make('organization_count')]);

    expect($projects->find(1)->attributes)->toBe(['organization_count' => 1])
        ->and($projects->find(3))->toBeNull();
    DB::enableQueryLog();
    $page = $projects->paginate();
    expect($page->total())->toBe(2)
        ->and($page->pluck('attributes.organization_count', 'key')->all())->toBe([1 => 1, 2 => 0])
        ->and(DB::getQueryLog())->toHaveCount(2);
});

it('restricts projects by a bound aggregate alias in `having()`', function (): void {
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::statement("insert into organizations values (7, 'North'), (9, 'South')");
    Project::addGlobalScope('south', static fn (Builder $query) => $query
        ->withCount(['organization' => static fn (Builder $query) => $query->where('name', 'South')])
        ->groupBy('projects.id')
        ->having('organization_count', '>', 0));
    $projects = ProjectResource::make()->attributes([Attribute::make('organization_count')]);

    expect($projects->find(1))->toBeNull()
        ->and($projects->find(2)->attributes)->toBe(['organization_count' => 1])
        ->and($projects->paginate()->total())->toBe(1);
});

it('applies the same global scope to totals and records before adding a key or list conditions', function (): void {
    $calls = 0;
    Project::addGlobalScope('visible', static function (Builder $query) use (&$calls): void {
        $calls++;
        $query->whereRaw('id = ? OR id = ?', [1, 2]);
    });

    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->withGlobalScope('tenant', static fn (Builder $query) => $query->where('organization_id', 7)));
    $page = $projects->paginate();

    expect($calls)->toBe(1)
        ->and($page->total())->toBe(1)
        ->and($page->pluck('key')->all())->toBe([1])
        ->and($projects->find(2))->toBeNull()
        ->and($projects->find(3))->toBeNull();
});

it('keeps lookups, counts and pages on the writer when the resource requests it', function (): void {
    $replica = new PDO('sqlite::memory:');
    $replica->exec('create table projects (id integer primary key)');
    DB::connection()->setReadPdo($replica);

    $projects = Resource::make(Project::class);
    expect($projects->find(3))->toBeNull();

    $projects->modifyQueryUsing(static fn (Builder $query) => $query->useWritePdo()->whereKey(3));
    $page = $projects->paginate();

    expect($projects->find(3)->key)->toBe(3)
        ->and($page->total())->toBe(1)
        ->and($page->pluck('key')->all())->toBe([3]);
});

it('keeps deferred conditions and restricted query sources for lookups and lists', function (): void {
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->fromSub(DB::table('projects')->whereIn('id', [1, 2]), 'selected_projects'))
        ->modifyQueryUsing(static fn (Builder $query) => $query->beforeQuery(static fn ($query) => $query->where('organization_id', 7)));

    expect($projects->find(1)->key)->toBe(1)
        ->and($projects->find(2))->toBeNull()
        ->and($projects->find(3))->toBeNull()
        ->and($projects->paginate()->pluck('key')->all())->toBe([1]);
});

it('paginates distinct model keys when a global scope joins multiple memberships', function (): void {
    DB::statement('create table memberships (project_id integer)');
    DB::statement('insert into memberships values (1), (1), (3)');
    Project::addGlobalScope('member', static fn (Builder $query) => $query->join('memberships', 'memberships.project_id', '=', 'projects.id'));
    $projects = Resource::make(Project::class)->list(RecordList::make()->paginated([1]));
    $page = $projects->paginate(page: 2);

    expect($page->total())->toBe(2)
        ->and($page->pluck('key')->all())->toBe([3]);
});

it('inherits the effective settings of a custom default list', function (): void {
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('name'), Attribute::make('status')])
        ->list(new class extends RecordList
        {
            public function getOnly(): array
            {
                return ['name'];
            }

            public function getQueryModifiers(): array
            {
                return [static fn (Builder $query) => $query->whereKey(3)];
            }

            public function getFilters(): array
            {
                return [TextFilter::make('name')];
            }

            protected function getConfiguredDefaultPaginationPageOption(): ?int
            {
                return 25;
            }
        })
        ->lists([
            'featured' => new class extends RecordList
            {
                protected function getQueryModifiers(): array
                {
                    return [static fn (Builder $query) => $query->whereKey([1, 3])];
                }

                public function getPaginationPageOptions(): array
                {
                    return [10, 25];
                }
            },
            'invalid' => RecordList::make()->paginated([10]),
        ]);

    $page = $projects->paginate(list: 'featured');
    expect($page->pluck('attributes', 'key')->all())->toBe([3 => ['name' => 'Elm']])
        ->and($page->perPage())->toBe(25)
        ->and($projects->paginate(list: 'featured', filters: ['name' => 'Oak'])->total())->toBe(0)
        ->and(static fn () => $projects->paginate(list: 'invalid'))->toThrow(LogicException::class)
        ->and(static fn () => $projects->paginate(list: 'invalid', perPage: 10))->toThrow(LogicException::class);
});

it('inherits a list without sharing changed filters or resetting restrictions', function (): void {
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->attributes([
            Attribute::make('name')->sortable(),
            Attribute::make('status'),
            Attribute::make('budget')->readable(false),
        ])
        ->lists([
            'featured' => RecordList::make()
                ->modifyQueryUsing(static fn (Builder $query) => $query->whereKey([3, 4])->orWhere('name', 'Ash'))
                ->filters(static fn (array $filters): array => [$filters[0]->attribute('name')]),
            'byName' => new class extends RecordList
            {
                public function getFilters(): array
                {
                    $filters = parent::getFilters();
                    $filters[0]->attribute('name');

                    return $filters;
                }
            },
            'plain' => RecordList::make()->defaultSort(null)->filters([])->sorts([]),
            'recent' => RecordList::make()
                ->defaultSort(null, 'desc')
                ->filters(static fn (array $filters): array => array_filter($filters, static fn (TextFilter $filter): bool => $filter->getName() === 'name')),
            'invalid' => RecordList::make()->modifyQueryUsing(static fn () => Project::query()),
        ])
        ->list(RecordList::make()
            ->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))
            ->filters([TextFilter::make('match')->attribute('status'), TextFilter::make('name')])
            ->defaultSort('name')
            ->paginated([2]));

    $page = $projects->paginate(list: 'featured');
    expect($page->pluck('key')->all())->toBe([6, 4])
        ->and($page->total())->toBe(2)
        ->and($page->perPage())->toBe(2)
        ->and($projects->paginate(list: 'featured', filters: ['match' => 'Ash'])->pluck('key')->all())->toBe([6])
        ->and($projects->paginate(list: 'byName', filters: ['match' => 'Ash'])->pluck('key')->all())->toBe([6])
        ->and($projects->paginate(filters: ['match' => 'closed'])->pluck('key')->all())->toBe([4])
        ->and($projects->paginate(list: 'plain')->pluck('key')->all())->toBe([1, 4])
        ->and($projects->paginate(list: 'recent', filters: ['name' => 'Oak'])->pluck('key')->all())->toBe([8, 5])
        ->and(static fn () => $projects->paginate(list: 'recent', filters: ['match' => 'open']))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate(list: 'plain', filters: ['match' => 'open']))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate(list: 'plain', sort: 'name'))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate(list: 'invalid'))->toThrow(LogicException::class);
});

it('checks both the group and attribute and rejects duplicate declarations', function (): void {
    $this->actingAs(new GenericUser(['id' => 1, 'manager' => true]));
    $group = AttributeGroup::make('details')->attributes([
        Attribute::make('name')->sortable(static fn (GenericUser $viewer): bool => $viewer->manager),
        Attribute::make('budget')->readable(false),
    ]);
    $projects = Resource::make(Project::class)->attributes([$group]);
    expect($projects->paginate(sort: 'name')->first()->attributes)->toBe(['name' => 'Ash']);

    $this->actingAs(new GenericUser(['id' => 2, 'manager' => false]));
    expect(static fn () => $projects->paginate(sort: 'name'))->toThrow(InvalidArgumentException::class);

    $projects->attributes([$group->readable(false), Attribute::make('budget')]);
    expect(static fn (): ?Record => $projects->find(1))->toThrow(LogicException::class);
});

it('keeps `requires()` inputs private to the calculation and respects attribute access', function (bool $allowed): void {
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('name'), Attribute::make('budget')->readable($allowed), Attribute::make('status')->readable(false)])
        ->table(Table::make()->columns([
            TextColumn::make('name'),
            TextColumn::make('funded')
                ->requires(['status'])
                ->requires(static fn (TextColumn $column): array => $column->getName() === 'funded' ? ['budget'] : [])
                ->state(static fn (Record $record): bool => ($record->attributes['budget'] ?? 0) > 50),
            TextColumn::make('summary')->state(static fn (Record $record): string => implode(':', $record->attributes)),
            TextColumn::make('status'),
        ]));

    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.1.props.state', $allowed)
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.2.props.state', 'Oak')
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.3.props.state', null)
        ->assertDontSee('budget');
    expect($projects->paginate()->first()->attributes)->toBe(['name' => 'Oak']);
})->with([true, false]);

it('plans only the table requested by `filament:load`', function (bool $useInterface): void {
    app()->bind(Record::class, ProjectRow::class);
    $projects = Resource::make(Project::class)->table(Table::make()->columns([
        TextColumn::make('name')->toggleable(isToggledHiddenByDefault: true),
        TextColumn::make('funded')->requires(['budget'])->state($useInterface
            ? static fn (HasLabel $row): ?string => $row->getLabel()
            : static fn (ProjectRow $row): string => $row->getLabel()),
    ]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([
        $projects->getTable()->lazyLoaded(),
        $projects->getTable()->key('other')->lazyLoaded()->columns([
            TextColumn::make('status')->requires(static fn (): never => throw new LogicException('Unrequested table.')),
        ]),
    ])])->register();

    DB::enableQueryLog();
    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.page.schema.0.props.records');
    expect(DB::getQueryLog())->toBeEmpty();

    $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'filament:load'])->assertOk()
        ->assertJsonPath('result.props.records.0.cells.0.props.state', 'Oak:60');
    expect(DB::getQueryLog())->toHaveCount(2);
})->with([false, true]);

it('keeps a projected boolean cast without exposing the model to entry callbacks', function (): void {
    $model = new class extends Project
    {
        protected $table = 'projects';

        protected $casts = ['active' => 'bool'];
    };
    $projects = Resource::make($model::class)->slug('projects')->attributes([Attribute::make('active')]);
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([
        IconEntry::make('active')->subject($projects->getRecordSubject(1))
            ->tooltip(static fn (array $subject): string => implode(',', array_keys($subject))),
    ])])->register();

    DB::enableQueryLog();
    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.boolean', true)
        ->assertJsonPath('props.page.schema.0.props.state', true)
        ->assertJsonPath('props.page.schema.0.props.tooltip', 'active');
    expect(DB::getQueryLog())->toHaveCount(1);
});

it('keeps display relationships and counts out of ordinary resource reads', function (): void {
    DB::statement('alter table projects add column tasks_count integer default 987654');
    $projects = Resource::make(Project::class)
        ->relationships(['organization', 'tasks'])
        ->attributes([Attribute::make('name'), Attribute::make('organization.name'), Attribute::make('tasks_count')])
        ->table(Table::make()->columns([
            TextColumn::make('name'),
            TextColumn::make('organization.name'),
            TextColumn::make('tasks_count')->counts('tasks'),
        ]));

    expect($projects->find(1)->attributes)->toBe(['name' => 'Oak'])
        ->and($projects->paginate()->first()->attributes)->toBe(['name' => 'Oak']);

    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([
        TextEntry::make('tasks_count')->subject($projects->getRecordSubject(1)),
        $projects->getTable()->columns([
            TextColumn::make('copy')->requires(['tasks_count'])->state(static fn (Record $record): int => $record->attributes['tasks_count'] ?? 0),
        ]),
    ])])->register();
    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('987654')
        ->assertJsonPath('props.page.schema.1.props.records.0.cells.0.props.state', 0);
});

it('rechecks access before showing saved or submitted columns', function (): void {
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('name'), Attribute::make('budget')->readable(static fn (GenericUser $user): bool => $user->manager)])
        ->table(Table::make()->columns([
            TextColumn::make('name'),
            TextColumn::make('budget')->toggleable(isToggledHiddenByDefault: true)->searchable(isIndividual: true),
        ])->reorderableColumns());
    $projects->pages(['history' => ResourcePage::route('/{record}/history')->content([$projects->getTable()])]);
    Panel::make('admin')->resources([$projects])->register();
    $request = ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['columnManager' => [
        'reordered' => true, 'columns' => [['name' => 'budget', 'visible' => true], ['name' => 'name', 'visible' => false]],
    ]]];
    $search = ['arguments' => ['columnSearches' => ['budget' => '60']]] + $request;
    $this->actingAs(new GenericUser(['id' => 1, 'manager' => true]));
    $this->postJson('/admin/projects/1/history', $search)->assertOk()->assertJsonPath('result.columns.*.name', ['name'])
        ->assertJsonPath('result.records.*.key', ['1']);
    $this->postJson('/admin/projects/1/history', $request)->assertOk()->assertJsonPath('result.records.0.cells.*.props.state', [60, 'Oak']);
    $this->get('/admin/projects/2/history', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.columns.*.name', ['budget', 'name']);
    $this->actingAs(new GenericUser(['id' => 1, 'manager' => false]));
    $this->postJson('/admin/projects/1/history', $search)->assertUnprocessable();
    $this->get('/admin/projects/1/history', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('budget');
    $this->postJson('/admin/projects/1/history', $request)->assertOk()->assertDontSee('budget')->assertJsonPath('result.records.0.cells.*.props.state', ['Oak']);
});

it('loads only requested relationships and aggregates for the whole page', function (int $size, bool $owners, bool $tasks, array $first, bool $toggleable): void {
    $fixture = json_decode(file_get_contents(__DIR__ . '/../../../conformance/schema-reads.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table organizations (id integer primary key, name text, email text)');
    DB::table('organizations')->insert($fixture['organizations']);
    DB::statement('create table tasks (id integer primary key, project_id integer)');
    DB::table('tasks')->insert($fixture['tasks']);
    DB::statement("with recursive numbers(n) as (values(10) union all select n + 1 from numbers where n < 110)
        insert into projects select n, 7, 1, 'Same', 'open', 123 from numbers");
    $loaded = [];

    foreach ([Project::class, Organization::class, Task::class] as $model) {
        $model::retrieved(static function (Model $record) use (&$loaded): void {
            $loaded[$record->getTable()][] = array_keys($record->getAttributes());
        });
    }
    $columns = [TextColumn::make('name')->formatStateUsing(static fn (string $state): string => $state)];

    if ($owners || $toggleable) {
        $columns[] = TextColumn::make('organization.name')->toggleable($toggleable, isToggledHiddenByDefault: ! $owners);
    }

    if ($tasks || $toggleable) {
        $columns[] = TextColumn::make('tasks_count')
            ->state(static fn (Record $record): never => throw new LogicException('Replaced state.'))
            ->counts(static fn (): string => $tasks ? 'tasks' : throw new LogicException('Hidden aggregate.'))
            ->toggleable($toggleable, isToggledHiddenByDefault: ! $tasks);
    }

    if ($toggleable) {
        app()->bind(Record::class, ProjectRow::class);
        $columns[] = TextColumn::make('status')->state(ProjectStatus::Open)
            ->formatStateUsing(static fn (HasLabel $state): ?string => $state->getLabel());
        $first[] = 'In progress';
        $columns[] = TextColumn::make('budget')->toggleable(isToggledHiddenByDefault: true)
            ->requires(static fn (): never => throw new LogicException('Hidden requirements.'));
    }

    $projects = Resource::make(Project::class)->relationships(['organization', 'tasks'])
        ->table(Table::make()->columns($columns)->paginated([$size]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();
    DB::enableQueryLog();
    $response = $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('@example.com');
    expect($response->json('props.page.schema.0.props.records.0.cells.*.props.state'))->toBe($first)
        ->and(DB::getQueryLog())->toHaveCount($owners ? 3 : 2)
        ->and($loaded['projects'])->toHaveCount($size)
        ->and($loaded['projects'][0])->toHaveCount(2 + (int) $owners + (int) $tasks)
        ->and($loaded['organizations'] ?? [])->toBe($owners ? array_fill(0, 2, ['id', 'name']) : [])
        ->and($loaded['tasks'] ?? [])->toBeEmpty();
})->with(array_map(array_values(...), json_decode(file_get_contents(__DIR__ . '/../../../conformance/schema-reads.json'), true, flags: JSON_THROW_ON_ERROR)['pages']))->with([false, true]);

it('shares related lists between columns and entries and batches each relationship for 50 rows', function (): void {
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::statement("insert into organizations values (7, 'North'), (9, 'South')");
    DB::statement('create table tasks (id integer primary key, project_id integer, title text, hours integer)');
    DB::statement("insert into tasks values (1, 1, 'Design', 0), (2, 1, 'Build', 5), (3, 2, 'Test', 3)");
    DB::statement("with recursive numbers(n) as (values(10) union all select n + 1 from numbers where n < 60)
        insert into projects select n, 7, 1, 'Same', 'open', 123 from numbers");

    $projects = Resource::make(Project::class)
        ->relationships(['organization', 'tasks'])
        ->list(RecordList::make()->groups(['organization.id', 'tasks.title']))
        ->attributes([Attribute::make('organization.id'), Attribute::make('organization.name'), Attribute::make('tasks.title'), Attribute::make('tasks.hours'), Attribute::make('tasks_count')])
        ->table(Table::make()->columns([
            TextColumn::make('organization.name'),
            TextColumn::make('tasks.title'),
            TextColumn::make('tasks.hours'),
            TextColumn::make('tasks_count')->counts('tasks')->sortable(),
        ])->paginated([50]));
    Panel::make('admin')->resources([$projects])->pages([
        Page::make('overview')->content([$projects->getTable()]),
        Page::make('detail')->content([TextEntry::make('tasks.title')->subject($projects->getRecordSubject(1))]),
    ])->register();

    DB::enableQueryLog();
    $response = $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonCount(50, 'props.page.schema.0.props.records')
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.0.props.state', 'North')
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.3.props.state', 2)
        ->assertJsonPath('props.page.schema.0.props.records.1.cells.1.props.items', [['state' => 'Test']])
        ->assertJsonPath('props.page.schema.0.props.records.2.cells.1.props.state', null);
    expect($response->json('props.page.schema.0.props.records.0.cells.1.props.items.*.state'))->toBe(['Design', 'Build'])
        ->and($response->json('props.page.schema.0.props.records.0.cells.2.props.items.*.state'))->toBe([0, 5])
        ->and(DB::getQueryLog())->toHaveCount(4);

    DB::flushQueryLog();
    $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['grouping' => 'organization.id', 'sort' => 'tasks_count']])
        ->assertOk()->assertJsonPath('result.records.0.group.key', '7');
    expect(DB::getQueryLog())->toHaveCount(4);
    $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['grouping' => 'tasks.title']])
        ->assertJsonValidationErrors('arguments.grouping');

    $detail = $this->get('/admin/detail', ['X-Inertia' => 'true'])->assertOk();
    expect($detail->json('props.page.schema.0.props.items.*.text'))->toBe(['Design', 'Build']);
});

it('checks the full parent for both column and resource view rules on related values', function (ProjectSummary $summary, bool $onColumn): void {
    DB::statement('create table tasks (id integer primary key, project_id integer, title text)');
    DB::statement("insert into tasks values (1, 1, 'Private'), (2, 2, 'Public')");
    $column = $onColumn ? TextColumn::fromAttribute($summary) : TextColumn::make($summary->value);

    if ($summary === ProjectSummary::Count) {
        $column->counts('tasks');
    }

    $projects = Resource::make(Project::class)->relationships(['tasks'])
        ->attributes([$onColumn ? Attribute::make($summary->value) : Attribute::fromAttribute($summary)])
        ->table(Table::make()->columns([$column->sortable()->searchable(isIndividual: true)]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('Private')
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.0.props.state', null)
        ->assertJsonPath('props.page.schema.0.props.records.1.cells.0.props.' . ($summary === ProjectSummary::Count ? 'state' : 'items.0.state'), $summary === ProjectSummary::Count ? 1 : 'Public');
    $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['sort' => $summary->value]])->assertUnprocessable();
    $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['columnSearches' => [$summary->value => '1']]])->assertUnprocessable();
})->with([ProjectSummary::Titles, ProjectSummary::Count])->with([false, true]);

it('keeps related group headings within the column view rule even when toggled off', function (bool $hidden): void {
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::statement("insert into organizations values (7, 'North'), (9, 'South')");
    $projects = Resource::make(Project::class)->relationships(['organization'])
        ->attributes([Attribute::make('name'), Attribute::make('organization.name')])
        ->list(RecordList::make()->defaultGroup('organization.name'))
        ->table(Table::make()->columns([
            TextColumn::make('name'),
            TextColumn::fromAttribute(ProjectSummary::Organization)->toggleable(isToggledHiddenByDefault: $hidden),
        ]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.0.key', '1')
        ->assertJsonPath('props.page.schema.0.props.records.0.group.title', '')
        ->assertJsonPath('props.page.schema.0.props.records.1.group.title', 'North');
})->with([false, true]);

it('cannot expose a restricted related field through a summary alias', function (bool $restricted): void {
    DB::statement('create table tasks (id integer primary key, project_id integer, hours integer)');
    DB::statement('insert into tasks values (1, 1, 13)');
    $projects = Resource::make(Project::class)->relationships(['tasks'])
        ->attributes([
            Attribute::make('total'),
            AttributeGroup::make('billing')->readable(! $restricted)->attributes([Attribute::make('tasks.hours')]),
        ])
        ->table(Table::make()->columns([TextColumn::make('total')->sum('tasks', 'hours')->searchable(isIndividual: true)->sortable()]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.0.props.state', $restricted ? null : 13);

    if ($restricted) {
        $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['sort' => 'total']])->assertUnprocessable();
        $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['columnSearches' => ['total' => '13']]])->assertUnprocessable();
    }
})->with([false, true]);

it('narrows each relationship aggregate independently without widening the readable tasks', function (): void {
    DB::statement('create table tasks (id integer primary key, project_id integer, open integer, hours integer)');
    DB::statement('insert into tasks values (1, 1, 1, 2), (2, 1, 1, 6), (3, 1, 0, 7), (4, 1, 1, 100), (5, 2, 0, 4)');
    DB::statement('create table approved_tasks (task_id integer primary key)');
    DB::statement('insert into approved_tasks values (2), (4)');
    Task::addGlobalScope('readable', static fn (Builder $query) => $query->where('hours', '<', 100));
    $open = ['tasks' => static fn (Builder $query) => $query->where('open', true)->orWhere('hours', 100)];
    $projects = Resource::make(Project::class)->relationships(['tasks'])->table(Table::make()->columns([
        TextColumn::make('all')->counts(['tasks']),
        TextColumn::make('open')->counts(static fn (): array => $open),
        TextColumn::make('closed')->counts(['tasks' => static fn (Builder $query) => $query->where('open', false)]),
        TextColumn::make('tasks.has_open')->exists($open)->searchable(isIndividual: true),
        TextColumn::make('tasks.hours')->sum($open, 'hours')->searchable(),
        TextColumn::make('average')->avg($open, 'hours'),
        TextColumn::make('minimum')->min($open, 'hours'),
        TextColumn::make('maximum')->max($open, 'hours'),
        TextColumn::make('approved')->sum(['tasks' => static fn (Builder $query) => $query->join('approved_tasks', 'tasks.id', '=', 'approved_tasks.task_id')->whereRaw('open = ? or hours = ?', [1, 100])], 'hours'),
    ]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();

    DB::enableQueryLog();
    $response = $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk();
    expect($response->json('props.page.schema.0.props.records.0.cells.*.props.state'))->toBe([3, 2, 1, true, 8, 4, 2, 6, 6])
        ->and($response->json('props.page.schema.0.props.records.1.cells.*.props.state'))->toBe([1, 0, 1, false, null, null, null, null, null])
        ->and(DB::getQueryLog())->toHaveCount(2);

    page($this, '/admin/overview')
        ->searchTable('8')->assertCountTableRecords(1)->assertCanSeeTableRecords([1])
        ->searchTable('6')->assertCountTableRecords(0)
        ->searchTable()->searchTableColumns(['tasks.has_open' => '1'])->assertCountTableRecords(1)->assertCanSeeTableRecords([1]);
});

it('searches related values and sorts by readable values and constrained aggregates before pagination', function (bool $standalone): void {
    $fixture = json_decode(file_get_contents(__DIR__ . '/../../../conformance/schema-reads.json'), true, flags: JSON_THROW_ON_ERROR)['related'];
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::statement("insert into organizations values (7, 'North'), (9, 'South')");
    DB::statement('create table tasks (id integer primary key, project_id integer, title text, open integer)');
    DB::table('tasks')->insert($fixture['tasks']);
    $table = Table::make()->columns([
        TextColumn::make('name')->searchable(),
        TextColumn::make('organization.name')->searchable()->sortable(),
        TextColumn::make('tasks.title')->searchable(isIndividual: true)->sortable(),
        TextColumn::make('open_tasks')->counts(['tasks' => static fn (Builder $query) => $query->where('open', true)])
            ->searchable(isIndividual: true)->sortable(),
    ])->paginated([1])->defaultSort('open_tasks', 'desc');
    $panel = Panel::make('admin');

    if ($standalone) {
        $table->query(Project::query());
    } else {
        $projects = Resource::make(Project::class)->relationships(['organization', 'tasks'])->table($table);
        $panel->resources([$projects]);
        $table = $projects->getTable();
    }

    $panel->pages([Page::make('overview')->content([$table])])->register();

    $page = page($this, '/admin/overview')->assertCanSeeTableRecords([2])
        ->assertTableColumnStateSet('organization.name', 'South', record: 2)
        ->assertTableColumnStateSet('open_tasks', 2, record: 2)
        ->searchTable($fixture['search']);

    foreach ($fixture['orders'] as $order) {
        $page->sortTable($order['column'], $order['direction'])->assertCanSeeTableRecords([$order['first']]);
    }

    $page
        ->searchTable('South Design')->assertCanSeeTableRecords([2])
        ->searchTableColumns(['open_tasks' => '1'])->assertCountTableRecords(0)
        ->searchTable()->assertCountTableRecords(1)->assertCanSeeTableRecords([1])
        ->searchTableColumns(['tasks.title' => 'Review 50%'])->assertCountTableRecords(1)->assertCanSeeTableRecords([1])
        ->searchTableColumns([])->searchTable('2')->assertCanSeeTableRecords([2]);
})->with([false, true]);

it('uses a matching named sort only when the aggregate is readable', function (bool $allowed): void {
    DB::statement('create table tasks (id integer primary key, project_id integer)');
    DB::statement('insert into tasks values (1, 1)');
    $projects = Resource::make(Project::class)->relationships($allowed ? ['tasks'] : [])
        ->table(Table::make()->columns([TextColumn::make('tasks_count')->counts('tasks')])
            ->sort('tasks_count', query: static fn (Builder $query) => $query->orderByDesc('id'))
            ->paginated([1]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();

    $response = $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['sort' => 'tasks_count']]);

    if ($allowed) {
        $response->assertOk()->assertJsonPath('result.records.0.key', '8');
    } else {
        $response->assertUnprocessable();
    }
})->with([false, true]);

it('resolves mapped search and sort fields on the related model within the allowed paths', function (bool $allowed): void {
    DB::statement('create table organizations (id integer primary key, name text, status text)');
    DB::statement("insert into organizations values (7, 'North', 'Waitlisted'), (9, 'South', 'Approved')");
    $projects = Resource::make(Project::class)->relationships(['organization'])
        ->attributes([Attribute::make('organization.name'), Attribute::make('organization.status')->readable($allowed)])
        ->table(Table::make()->columns([
            TextColumn::make('organization.name')->searchable(['status'], isIndividual: true)->sortable(['status']),
        ])->paginated([1]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();

    if (! $allowed) {
        $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['sort' => 'organization.name']])->assertUnprocessable();
        $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['columnSearches' => ['organization.name' => 'Approved']]])->assertUnprocessable();

        return;
    }

    page($this, '/admin/overview')->sortTable('organization.name')->assertCanSeeTableRecords([2])
        ->searchTable('Waitlisted')->assertCanSeeTableRecords([1])
        ->searchTable('open')->assertCountTableRecords(0);
})->with([false, true]);

it('keeps pivot constraints between related filters on each project when displaying, counting and searching members', function (): void {
    DB::statement('alter table projects add column joined_at text');
    DB::statement("update projects set joined_at = '2026-03-01' where id in (1, 2)");
    DB::statement("update projects set name = 'Alice' where id = 1");
    DB::statement("update projects set name = 'Bob' where id = 2");
    DB::statement("update projects set name = 'Alex', joined_at = '2020-01-01' where id = 3");
    DB::statement('create table memberships (project_id integer, member_id integer, role text)');
    DB::statement("insert into memberships values (1, 1, 'editor'), (1, 2, 'editor'), (1, 3, 'editor'), (2, 1, 'viewer')");
    $projects = Resource::make(Project::class)->relationships(['editors'])->table(Table::make()->columns([
        TextColumn::make('editors.name')->searchable(),
        TextColumn::make('editors_count')->counts('editors')->searchable(isIndividual: true),
    ]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();

    DB::enableQueryLog();
    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.0.props.items', [['state' => 'Alice']])
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.1.props.state', 1)
        ->assertJsonPath('props.page.schema.0.props.records.1.cells.1.props.state', 0);
    expect(DB::getQueryLog())->toHaveCount(3);

    page($this, '/admin/overview')->searchTable('Alice')->assertCountTableRecords(1)->assertCanSeeTableRecords([1])
        ->searchTable()->searchTableColumns(['editors_count' => '1'])->assertCountTableRecords(1)->assertCanSeeTableRecords([1]);
});

it('lists one value per morph-to-many link of the project, blank ones included, and searches only its own links', function (): void {
    DB::statement('create table labels (id integer primary key, name text, kind text)');
    DB::statement("insert into labels values (1, 'Red', null), (2, 'Blue', 'team'), (3, 'Green', null)");
    DB::statement('create table labelables (label_id integer, labelable_id integer, labelable_type text)');
    DB::table('labelables')->insert([
        ['label_id' => 1, 'labelable_id' => 1, 'labelable_type' => Project::class],
        ['label_id' => 2, 'labelable_id' => 1, 'labelable_type' => Project::class],
        // An organization with the same key as project 1.
        ['label_id' => 3, 'labelable_id' => 1, 'labelable_type' => Organization::class],
    ]);
    $projects = Resource::make(Project::class)->relationships(['labels'])->table(Table::make()->columns([
        TextColumn::make('labels.name')->searchable(),
        TextColumn::make('untyped')
            ->requires(['labels.name', 'labels.kind'])
            ->state(static fn (Record $record): array => array_keys(array_filter(array_combine($record->attributes['labels.name'] ?? [], $record->attributes['labels.kind'] ?? []), is_null(...)))),
    ]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.0.props.items', [['state' => 'Red'], ['state' => 'Blue']])
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.1.props.items', [['state' => 'Red']]);

    page($this, '/admin/overview')->searchTable('Blue')->assertCountTableRecords(1)->assertCanSeeTableRecords([1])
        ->searchTable('Green')->assertCountTableRecords(0);
});

it('lists one value per morph-many row of the project in the relationship order, without rows of other models', function (): void {
    DB::statement('create table attachments (id integer primary key, attachable_id integer, attachable_type text, name text, position integer)');
    DB::table('attachments')->insert([
        ['attachable_id' => 1, 'attachable_type' => Project::class, 'name' => 'Brief', 'position' => 2],
        ['attachable_id' => 1, 'attachable_type' => Project::class, 'name' => null, 'position' => 1],
        // An organization with the same key as project 1.
        ['attachable_id' => 1, 'attachable_type' => Organization::class, 'name' => 'Invoice', 'position' => 0],
    ]);
    $projects = Resource::make(Project::class)->relationships(['attachments'])->table(Table::make()->columns([
        TextColumn::make('files')
            ->requires(['attachments.name', 'attachments.position'])
            ->state(static fn (Record $record): array => array_map(strval(...), [...$record->attributes['attachments.position'] ?? [], ...array_filter($record->attributes['attachments.name'] ?? [])])),
    ]));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.0.props.items', [['state' => '1'], ['state' => '2'], ['state' => 'Brief']]);
});

it('respects existing eager load restrictions and hidden relationships even for counts', function (bool $hidden): void {
    DB::statement('create table tasks (id integer primary key, project_id integer, hours integer)');
    DB::statement('insert into tasks values (1, 1, 2), (2, 1, 8)');
    $projects = new class(Project::class) extends ProjectResource
    {
        protected function getEloquentQuery(): Builder
        {
            return parent::getEloquentQuery()->with(['tasks' => static fn (HasMany $tasks) => $tasks->where('hours', '<', 5)]);
        }
    };

    if ($hidden) {
        $projects->modifyQueryUsing(static function (Builder $query): void {
            $query->getModel()->makeHidden('tasks');
        });
    }

    $projects->relationships(['tasks'])
        ->table(Table::make()->columns([
            TextColumn::make('tasks.hours')->searchable(isIndividual: true)->sortable(),
            TextColumn::make('tasks_count')->counts('tasks')->searchable(isIndividual: true)->sortable(),
            TextColumn::make('large')->exists(['tasks' => static fn (Builder $query) => $query->where('hours', '>', 5)]),
        ])->defaultSort('tasks_count', 'desc'));
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.0.props.items', $hidden ? null : [['state' => 2]])
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.1.props.state', $hidden ? null : 1)
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.2.props.state', $hidden ? null : false);

    if ($hidden) {
        foreach (['tasks.hours', 'tasks_count'] as $target) {
            $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['columnSearches' => [$target => '2']]])->assertUnprocessable();
            $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['sort' => $target]])->assertUnprocessable();
        }

        return;
    }

    page($this, '/admin/overview')
        ->searchTable('8')->assertCountTableRecords(0)
        ->searchTable()->searchTableColumns(['tasks_count' => '2'])->assertCountTableRecords(0)
        ->searchTableColumns(['tasks_count' => '1'])->assertCanSeeTableRecords([1]);
})->with([false, true]);

it('shares one authorized record and one organization only when the detail is requested', function (bool $embedded): void {
    DB::statement('create table organizations (id integer primary key, name text, email text)');
    DB::statement("insert into organizations values (7, 'North', 'north@example.com')");
    $projects = Resource::make(Project::class)->relationships(['organization'])
        ->attributes([Attribute::make('organization.name'), Attribute::make('organization.email'), Attribute::make('budget')])
        ->authorizeRecordUsing(static fn (Project $record): bool => $record->budget === 60);
    $components = [
        Section::make('Details')->key('details')->schema(Schema::make()->lazyLoaded()->subject($projects->getRecordSubject(1))->components([
            Section::make('Owner')->schema([TextEntry::make('organization.name')]),
            Section::make('Contact')->schema([TextEntry::make('organization.email')]),
            TextEntry::make('later')->key('later')->lazyLoaded()->requires(static fn (): never => throw new LogicException('Lazy entry.')),
            Section::make('More')->key('more')->lazyLoaded()->schema([
                TextEntry::make('status')->requires(static fn (): never => throw new LogicException('Deferred entry.')),
            ]),
            TextEntry::make('funded')
                ->requires(['budget'])
                ->state(static fn (array $subject): string => $subject === ['budget' => 60] ? 'Funded' : 'Unknown'),
        ])),
    ];
    Panel::make('admin')->resources([$projects])->pages([Page::make('overview')->content($components)])
        ->embeddableSchemas([Schema::make('overview')->components($components)])->register();
    DB::enableQueryLog();
    $url = '/admin/overview';

    if ($embedded) {
        $url = $this->getJson('/admin/_schemas/overview')->assertOk()->json('methodsUrl');
    } else {
        $this->get($url, ['X-Inertia' => 'true'])->assertOk();
    }
    expect(DB::getQueryLog())->toBeEmpty();
    $load = ['component' => 'details', 'method' => 'filament:load'];
    $this->postJson($url, $load)->assertOk()->assertSee('North')->assertSee('north@example.com')->assertSee('Funded')->assertDontSee('budget');
    expect(DB::getQueryLog())->toHaveCount(2);
    DB::table('projects')->where('id', 1)->update(['budget' => 0]);
    DB::flushQueryLog();
    $this->postJson($url, $load)->assertNotFound();
    expect(DB::getQueryLog())->toHaveCount(1);
})->with([false, true]);

it('counts matching rows and loads only the requested page', function (): void {
    $this->actingAs(new GenericUser(['id' => 1, 'tenant' => 1]));
    DB::table('projects')->delete();
    DB::statement("with recursive numbers(n) as (values(1) union all select n + 1 from numbers where n < 10000)
        insert into projects select n, n % 2, n % 3 != 0, 'Same', 'open', 123 from numbers");
    $loaded = [];
    Project::retrieved(static function (Project $project) use (&$loaded): void {
        $loaded[] = array_keys($project->getAttributes());
    });
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query, GenericUser $user) => $query->where('organization_id', $user->tenant))
        ->attributes([Attribute::make('name')->sortable(), Attribute::make('status')])
        ->list(RecordList::make()->filters([TextFilter::make('status')]))
        ->lists(['active' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))]);

    DB::enableQueryLog();
    $page = $projects->paginate(list: 'active', filters: ['status' => 'open'], sort: 'name', direction: 'desc', page: 40, perPage: 25);

    expect(DB::getQueryLog())->toHaveCount(2)
        ->and($loaded)->toBe(array_fill(0, 25, ['id', 'name', 'status']))
        ->and($page->total())->toBe(3333)
        ->and($page->items()[0]->key)->toBe(7073);
});

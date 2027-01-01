<?php

namespace Filament\Tests\DataSources;

use Filament\Attribute as RecordAttribute;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute as ResourceAttribute;
use Filament\Resources\DataSource;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TrashedFilter;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Tables\Columns\CheckboxColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

class Organization extends Model {}

class Project extends Model
{
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}

class SoftDeletingProject extends Project
{
    use SoftDeletes;

    protected $table = 'projects';
}

enum ProjectAttribute: string implements HasAttribute
{
    case Name = 'name';
    case Status = 'status';
    case Budget = 'budget';

    public function getAttribute(): RecordAttribute
    {
        // Auditor 2 may never view budgets, nor the names of closed projects.
        return match ($this) {
            self::Name => RecordAttribute::make($this)->sortable()->authorizeView(static fn (?Authenticatable $user, Project | array | null $record): Response => ($user?->getAuthIdentifier() === 2) && (data_get($record, 'status') === 'closed') ? Response::deny() : Response::allow()),
            self::Status => RecordAttribute::make($this),
            self::Budget => RecordAttribute::make($this)->sortable()->authorizeView(static fn (?Authenticatable $user): Response => $user?->getAuthIdentifier() === 2 ? Response::deny() : Response::allow()),
        };
    }
}

enum CountryAttribute: string implements HasAttribute
{
    case Name = 'name';
    case Region = 'region';
    case Population = 'population';

    public function getAttribute(): RecordAttribute
    {
        return match ($this) {
            self::Name => RecordAttribute::make($this)->sortable(),
            // Auditor 2 may never view a population.
            self::Population => RecordAttribute::make($this)->authorizeView(static fn (?Authenticatable $user): Response => $user?->getAuthIdentifier() === 2 ? Response::deny() : Response::allow()),
            // Auditor 2 may not view the region of an Asian country.
            self::Region => RecordAttribute::make($this)->authorizeView(static fn (?Authenticatable $user, ?array $record): Response => ($user?->getAuthIdentifier() === 2) && (($record['region'] ?? null) === 'asia') ? Response::deny() : Response::allow()),
        };
    }
}

/** @return array<string, mixed> */
function fixture(): array
{
    return json_decode(file_get_contents(__DIR__ . '/../../../conformance/data-requests.json'), true, flags: JSON_THROW_ON_ERROR);
}

function registerFixture(): void
{
    $statuses = SelectFilter::make('status')->options(['open' => 'Open', 'closed' => 'Closed']);
    $cost = Filter::make('cost')
        ->form([TextInput::make('from')->integer(), TextInput::make('until')->integer()])
        ->query(static fn (Builder $query, array $data) => $query
            ->when(filled($data['from']), static fn (Builder $query) => $query->where('budget', '>=', $data['from']))
            ->when(filled($data['until']), static fn (Builder $query) => $query->where('budget', '<=', $data['until'])));
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->authorizeResourceUsing(static fn (Authenticatable $user): bool => $user->getAuthIdentifier() !== 3)
        ->relationships(['organization'])
        ->attributes(ProjectAttribute::class)
        ->recordTitleAttribute('name')
        ->list(RecordList::make()->groups(['organization.name'])->filters([$statuses, $cost])->defaultSort('name')->paginated([2, 5]))
        ->lists([
            'simple' => RecordList::make()->paginationMode(PaginationMode::Simple),
            'cursor' => RecordList::make()->paginationMode(PaginationMode::Cursor),
            'active' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true)),
            'assignable' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true)->where('status', 'open')),
            'closed' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('status', 'closed')),
        ])
        ->dataSource(static fn (DataSource $source): DataSource => $source
            ->lists(['active', 'assignable', 'simple', 'cursor'])
            ->only(['name', 'status', 'budget', 'organization.name']));

    Panel::make('admin')
        ->pages([])
        ->resources([
            $projects,
            Resource::make(Project::class)->slug('archive')->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))->dataSource(),
            Resource::make(Project::class)
                ->slug('directory')
                ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
                ->relationships(['organization'])
                ->attributes([
                    ResourceAttribute::fromAttribute(ProjectAttribute::Name),
                    ResourceAttribute::fromAttribute(ProjectAttribute::Status),
                    ResourceAttribute::fromAttribute(ProjectAttribute::Budget)->readable(false),
                    ResourceAttribute::make('organization.name')->readable(false),
                ])
                ->recordTitleAttribute('name')
                ->list(RecordList::make()
                    ->sort('budget', query: static fn (Builder $query) => $query->orderBy('budget'))
                    ->paginated([2, 5]))
                ->lists(['statuses' => RecordList::make()->only(['status'])])
                ->dataSource(static fn (DataSource $source): DataSource => $source->lists(['statuses'])->only(['name', 'status', 'budget', 'organization.name'])),
            Resource::make(Project::class)->slug('catalog'),
        ])
        ->register();

    $countries = fixture()['countries'];

    DataSource::make('countries')
        ->attributes(CountryAttribute::class)
        ->recordTitleAttribute('name')
        ->list(RecordList::make()
            ->filters([SelectFilter::make('region')->options(['europe' => 'Europe', 'asia' => 'Asia', 'americas' => 'Americas'])])
            ->sort('region_then_name')
            ->defaultSort('name')
            ->paginated([2, 5]))
        ->records(static fn (array $filters, ?string $sortColumn, string $sortDirection, ?string $search, ?array $keys): array => collect($countries)
            ->filter(static fn (array $country, string $key): bool => (($filters['region'] ?? $country['region']) === $country['region'])
                && (($search === null) || str_contains(mb_strtolower($country['name']), mb_strtolower($search)))
                && (($keys === null) || in_array($key, $keys, true)))
            ->sortBy($sortColumn === 'region_then_name' ? [['region', $sortDirection], ['name', $sortDirection]] : ($sortColumn ?? 'name'), descending: $sortDirection === 'desc')
            ->all())
        ->register();
}

beforeEach(function (): void {
    $projects = json_decode(file_get_contents(__DIR__ . '/../../../conformance/reads.json'), true, flags: JSON_THROW_ON_ERROR)['projects'];
    DB::statement('create table projects (id integer primary key, organization_id integer, active boolean, name text, status text, budget integer)');
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::table('projects')->insert($projects);
    DB::table('organizations')->insert(fixture()['organizations']);
});

it('groups resource data by a relationship offered alongside the attribute enum', function (): void {
    registerFixture();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->postJson('/admin/_data/projects', ['attributes' => ['name'], 'grouping' => 'organization.name'])
        ->assertOk()->assertJsonPath('grouping', 'organization.name')->assertJsonPath('groupingDirection', 'asc')
        ->assertJsonPath('records.0.group.key', 'North')
        ->assertJsonCount(1, 'records.0.attributes');
});

it('omits attributes hidden by a model scope when listing trashed records', function (): void {
    DB::statement('alter table projects add column deleted_at datetime');
    DB::table('projects')->where('id', 1)->update(['deleted_at' => now()]);
    SoftDeletingProject::addGlobalScope('budgets', static function (Builder $query): void {
        if (in_array(SoftDeletingScope::class, $query->removedScopes(), true)) {
            $query->getModel()->makeHidden('budget');
        }
    });

    $projects = Resource::make(SoftDeletingProject::class)
        ->slug('projects')
        ->attributes(ProjectAttribute::class)
        ->list(RecordList::make()->filters([TrashedFilter::make()]))
        ->dataSource();
    Panel::make('admin')->pages([])->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->postJson('/admin/_data/projects')->assertOk()->assertJsonStructure(['records' => [['attributes' => ['budget']]]]);
    $this->postJson('/admin/_data/projects', ['filters' => ['trashed' => ['value' => '0']]])
        ->assertOk()
        ->assertJsonPath('records.0.attributes.name', 'Oak')
        ->assertJsonMissingPath('records.0.attributes.budget');
});

it('answers the shared data requests', function (): void {
    registerFixture();

    $responses = json_decode(file_get_contents(__DIR__ . '/../../../conformance/data-requests.json'), flags: JSON_THROW_ON_ERROR)->cases;

    foreach (fixture()['cases'] as $index => $case) {
        Auth::forgetGuards();
        $caller = $case['caller'] ?? 'member';

        if ($caller !== 'guest') {
            $this->actingAs(new GenericUser(['id' => ['blocked' => 3, 'auditor' => 2][$caller] ?? 1]));
        }

        $response = $this->call('POST', $case['path'], server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode($responses[$index]->json));

        expect($response->getStatusCode())->toBe($case['status'], json_encode($case));

        if (isset($case['response'])) {
            expect($response->getContent())->toBe(json_encode($responses[$index]->response), json_encode($case['json']));
        } elseif (isset($case['parameter'])) {
            $response->assertExactJson(['message' => 'Invalid data request.', 'parameter' => $case['parameter']]);
        }
    }
});

it('uses numbered options and lookups with a cursor provider', function (): void {
    DataSource::make('cities')
        ->attributes(CountryAttribute::class)
        ->recordTitleAttribute('name')
        ->list(RecordList::make()->defaultSort('name', 'desc')->paginated([1])->paginationMode(PaginationMode::Cursor))
        ->records(static function (PaginationMode $paginationMode, int $page, ?string $search, ?array $keys, ?string $sortColumn, string $sortDirection, ?string $listSearch): CursorPaginator | Paginator {
            $cities = [3 => ['id' => 3, 'name' => 'Oslo'], 5 => ['id' => 5, 'name' => 'Oxford']];

            if ($keys === null) {
                expect($sortColumn)->toBe('name')->and($sortDirection)->toBe('desc')->and($listSearch)->toBeNull();
            }

            if ($paginationMode === PaginationMode::Cursor) {
                $paginator = new CursorPaginator($cities, 1, null, ['parameters' => ['id']]);

                return $paginator->setCollection($paginator->getCollection()->keyBy('id'));
            }

            expect($paginationMode)->toBe(PaginationMode::Simple);
            $matches = array_filter($cities, static fn (array $city): bool => (($keys === null) || in_array((string) $city['id'], $keys, true)) && (($search === null) || str_starts_with($city['name'], $search)));

            return new Paginator(array_slice($matches, $page - 1, preserve_keys: true), 1, $page);
        })
        ->register();

    $this->actingAs(new GenericUser(['id' => 1]));
    $this->postJson('/_data/cities')->assertOk()->assertJsonPath('records.0.key', '3')->assertJsonStructure(['nextCursor']);
    $this->postJson('/_data/cities', ['options' => ['page' => 1]])->assertExactJson(['options' => [['value' => '3', 'label' => 'Oslo']], 'hasMore' => true]);
    $this->postJson('/_data/cities', ['options' => ['page' => 2, 'search' => 'O']])->assertExactJson(['options' => [['value' => '5', 'label' => 'Oxford']], 'hasMore' => false]);
    $this->postJson('/_data/cities', ['optionLabels' => ['5']])->assertExactJson(['optionLabels' => ['5' => 'Oxford']]);
    $this->postJson('/_data/cities', ['key' => '5'])->assertJsonPath('record.key', '5');
});

it('loads resource options and labels independently of the listing mode', function (): void {
    $projects = Resource::make(Project::class)
        ->attributes(ProjectAttribute::class)
        ->recordTitleAttribute('name')
        ->list(RecordList::make()->paginationMode(static fn (): never => throw new LogicException('Only list reads resolve the mode.')))
        ->dataSource();
    Panel::make('admin')->pages([])->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->postJson('/admin/_data/projects', ['options' => ['search' => 'Elm', 'page' => 1]])->assertOk()->assertJsonPath('options.0.label', 'Elm');
    $this->postJson('/admin/_data/projects', ['optionLabels' => ['3']])->assertOk()->assertJsonPath('optionLabels.3', 'Elm');
});

it('uses the original sort value for a sparse cursor page without exposing it', function (): void {
    registerFixture();
    $this->actingAs(new GenericUser(['id' => 1]));
    $request = ['list' => 'cursor', 'filters' => ['status' => 'open'], 'attributes' => ['status']];
    $url = '/admin/_data/projects';
    $first = $this->postJson($url, $request)->assertOk()->assertJsonPath('records.1.key', '3')->json('nextCursor');
    $next = $this->postJson($url, $request + ['cursor' => $first])->assertOk()->assertJsonPath('records', [
        ['key' => '1', 'attributes' => ['status' => 'open']],
        ['key' => '5', 'attributes' => ['status' => 'open']],
    ])->json('nextCursor');
    $this->postJson($url, $request + ['cursor' => $next])->assertOk()->assertJsonPath('records.0.key', '8')->assertJsonPath('nextCursor', null);
});

it('reads each data request through the registered resource query', function (): void {
    registerFixture();
    $this->actingAs(new GenericUser(['id' => 1]));
    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->postJson('/admin/_data/projects', ['attributes' => ['name']])->assertOk();

    expect(implode("\n", $queries))->toContain('"organization_id" = ?');
});

it('rejects a request that is not a JSON object', function (): void {
    registerFixture();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->call('POST', '/admin/_data/projects', content: '["name"]', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'])
        ->assertStatus(422)
        ->assertExactJson(['message' => 'Invalid data request.', 'parameter' => 'body']);
    $this->call('POST', '/admin/_data/projects', content: '{}', server: ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'])
        ->assertStatus(422);
});

it('keeps `getAttributes()` restrictions when a panel supplies an enum', function (): void {
    $projects = new class(Project::class) extends Resource
    {
        public function getAttributes(): array
        {
            return [
                ResourceAttribute::fromAttribute(ProjectAttribute::Name),
                ResourceAttribute::make('organization.name')->readable(false),
            ];
        }
    };
    $projects->attributes(ProjectAttribute::class)
        ->relationships(['organization'])
        ->dataSource(static fn (DataSource $source): DataSource => $source->only(['name', 'organization.name']));
    Panel::make('admin')->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->postJson('/admin/_data/projects', ['key' => '1', 'attributes' => ['organization.name']])->assertUnprocessable();
});

it('requires a relationship the resource allows before a source can name its values', function (): void {
    Panel::make('admin')
        ->pages([])
        ->resources([Resource::make(Project::class)->dataSource(static fn (DataSource $source): DataSource => $source->only(['organization.name']))])
        ->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->withoutExceptionHandling();

    $this->postJson('/admin/_data/projects', []);
})->throws(LogicException::class, 'needs a relationship listed in `relationships()`');

it('describes the allowed list searches before a service reads records', function (): void {
    DataSource::make('places')->attributes(CountryAttribute::class)
        ->list(RecordList::make()->searchable(['name', 'population'])->individuallySearchable(['region']))
        ->records(static function (?string $search, ?string $listSearch, array $searchColumns, array $searchWords, array $columnSearches, array $columnSearchWords): array {
            expect($search)->toBeNull()->and($listSearch)->toBe('New "South Wales"')->and($searchColumns)->toBe(['name'])
                ->and($searchWords)->toBe(['New', 'South Wales'])
                ->and($columnSearches)->toBe(['region' => 'a b'])->and($columnSearchWords)->toBe(['region' => ['a', 'b']]);

            return [];
        })->register();
    $this->actingAs(new GenericUser(['id' => 2]));
    $this->postJson('/_data/places', ['search' => 'New "South Wales"', 'columnSearches' => ['region' => 'a b']])->assertOk()->assertJsonPath('total', 0);

    foreach ([['columnSearches' => ['name' => 'a']], ['columnSearches' => []], ['options' => [], 'search' => 'abc'], ['key' => 'fr', 'columnSearches' => ['region' => 'a']]] as $invalid) {
        $this->postJson('/_data/places', $invalid)->assertUnprocessable();
    }
});

enum CountryAccess: string implements HasAttribute
{
    case Active = 'active';

    public function getAttribute(): RecordAttribute
    {
        return RecordAttribute::make($this)
            ->authorizeView(static fn (?Record $record): Response => $record?->key === 'jp' ? Response::deny() : Response::allow())
            ->authorizeUpdate(static fn (Record $record): Response => $record->key === 'fr' ? Response::allow() : Response::deny());
    }
}

it('checks grouping access on each custom table record', function (): void {
    $table = Table::make()
        ->list(RecordList::make()->only(['region', 'active'])->defaultGroup(Group::make('region')
            ->getTitleFromRecordUsing(static fn (Record $record): string => implode(':', $record->attributes))))
        ->columns([TextColumn::fromAttribute(CountryAttribute::Region), CheckboxColumn::fromAttribute(CountryAccess::Active)->updateStateUsing(static fn (): bool => true), TextColumn::make('name')])
        ->records(static fn (): array => [
            'jp' => ['name' => 'Japan', 'region' => 'asia', 'active' => true],
            'fr' => ['name' => 'France', 'region' => 'europe', 'active' => true],
        ]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $this->actingAs(new GenericUser(['id' => 2]));

    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.1.cells.1.props.disabled', false)
        ->assertJsonPath('props.page.schema.0.props.records.*.group.key', [null, 'europe'])
        ->assertJsonPath('props.page.schema.0.props.records.*.group.title', ['', 'europe:1']);
});

it('passes only authorized list grouping to `records()` and keeps group keys outside sparse attributes', function (): void {
    $reads = [];
    DataSource::make('countries')
        ->attributes(CountryAttribute::class)
        ->recordTitleAttribute('name')
        ->list(RecordList::make()->groups(['region', 'population'])->defaultGroup('region', direction: 'desc'))
        ->records(static function (?string $grouping, string $groupingDirection) use (&$reads): array {
            $reads[] = [$grouping, $groupingDirection];

            return ['fr' => ['name' => 'France', 'region' => 'europe']];
        })
        ->register();
    $this->actingAs(new GenericUser(['id' => 2]));

    $this->postJson('/_data/countries', ['attributes' => ['name']])->assertOk()
        ->assertJsonPath('grouping', 'region')->assertJsonPath('groupingDirection', 'desc')
        ->assertJsonPath('records.0.attributes', ['name' => 'France'])
        ->assertJsonPath('records.0.group', ['id' => 'region', 'key' => 'europe', 'title' => 'europe']);
    $this->postJson('/_data/countries', ['grouping' => 'region', 'groupingDirection' => 'asc'])->assertOk();
    $this->postJson('/_data/countries', ['grouping' => ''])->assertOk()->assertJsonMissingPath('records.0.group');
    $this->postJson('/_data/countries', ['options' => []])->assertOk()->assertJsonPath('options.0.label', 'France');

    foreach ([
        ['grouping' => 'population'],
        ['grouping' => []],
        ['grouping' => 'region', 'groupingDirection' => 'invalid'],
        ['options' => [], 'grouping' => 'region'],
        ['optionLabels' => ['fr'], 'groupingDirection' => 'asc'],
        ['key' => 'fr', 'grouping' => 'region'],
    ] as $invalid) {
        $this->postJson('/_data/countries', $invalid)->assertUnprocessable();
    }

    expect($reads)->toBe([['region', 'desc'], ['region', 'asc'], [null, 'asc'], [null, 'asc']]);
});

it('cannot widen the search attributes of a standalone source through `defaultList()`', function (): void {
    DataSource::make('places')->attributes(CountryAttribute::class)
        ->list(RecordList::make()->only(['name'])->searchable(['region'])->individuallySearchable(['region']))
        ->defaultList(static fn (RecordList $list): RecordList => $list->only(['name', 'region']))
        ->records(static fn (): never => throw new LogicException('Denied read'))->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    foreach ([['search' => 'asia'], ['columnSearches' => ['region' => 'asia']]] as $request) {
        $this->postJson('/_data/places', $request)->assertUnprocessable();
    }
});

it('keeps the API and table embedding separate from data requests', function (): void {
    Panel::make('admin')->pages([])->resources([Resource::make(Project::class)->api()])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->postJson('/admin/_data/projects', [])->assertNotFound();
});

it("labels options by key when the caller may never view a standalone source's title", function (): void {
    DataSource::make('populations')
        ->attributes(CountryAttribute::class)
        ->recordTitleAttribute('population')
        ->list(RecordList::make())
        ->records(static fn (?string $search): array => collect(fixture()['countries'])
            ->map(static fn (array $country): array => [...$country, 'population' => "{$country['name']} people"])
            ->filter(static fn (array $country): bool => ($search === null) || str_contains($country['population'], $search))
            ->all())
        ->register();

    $this->actingAs(new GenericUser(['id' => 1]));
    $this->postJson('/_data/populations', ['optionLabels' => ['fr']])->assertExactJson(['optionLabels' => ['fr' => 'France people']]);

    $this->actingAs(new GenericUser(['id' => 2]));
    $this->postJson('/_data/populations', ['optionLabels' => ['fr']])->assertExactJson(['optionLabels' => ['fr' => 'fr']]);
    $this->postJson('/_data/populations', ['options' => ['search' => 'people', 'page' => 1]])->assertExactJson(['options' => [], 'hasMore' => false]);
});

it("offers only the values and title a standalone source's list selects", function (): void {
    DataSource::make('regions')
        ->attributes(CountryAttribute::class)
        ->recordTitleAttribute('name')
        ->list(RecordList::make()->only(['region']))
        ->records(static fn (?string $search): array => collect(fixture()['countries'])
            ->filter(static fn (array $country): bool => ($search === null) || str_contains($country['name'], $search))
            ->all())
        ->register();

    $this->postJson('/_data/regions', ['attributes' => ['name']])->assertStatus(422)->assertJsonPath('parameter', 'attributes');
    $this->postJson('/_data/regions', ['options' => ['search' => 'Fr', 'page' => 1]])->assertExactJson(['options' => [], 'hasMore' => false]);
    $this->postJson('/_data/regions', ['optionLabels' => ['fr']])->assertExactJson(['optionLabels' => ['fr' => 'fr']]);
    $this->postJson('/_data/regions', ['key' => 'fr'])->assertJsonPath('record.attributes', ['name' => 'France', 'region' => 'europe']);
});

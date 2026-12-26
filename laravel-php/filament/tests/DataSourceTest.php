<?php

namespace Filament\Tests\DataSources;

use Filament\Attribute as RecordAttribute;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\TextInput;
use Filament\Panel;
use Filament\Resources\Attribute as ResourceAttribute;
use Filament\Resources\DataSource;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
        ->list(RecordList::make()->filters([$statuses, $cost])->defaultSort('name')->paginated([2, 5]))
        ->lists([
            'active' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true)),
            'assignable' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true)->where('status', 'open')),
            'closed' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('status', 'closed')),
        ])
        ->dataSource(static fn (DataSource $source) => $source
            ->lists(['active', 'assignable'])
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
                ->list(RecordList::make()->paginated([2, 5]))
                ->lists(['statuses' => RecordList::make()->only(['status'])])
                ->dataSource(static fn (DataSource $source) => $source->lists(['statuses'])->only(['name', 'status', 'budget', 'organization.name'])),
            Resource::make(Project::class)->slug('catalog'),
        ])
        ->register();

    $countries = fixture()['countries'];

    DataSource::make('countries')
        ->attributes(CountryAttribute::class)
        ->recordTitleAttribute('name')
        ->list(RecordList::make()
            ->filters([SelectFilter::make('region')->options(['europe' => 'Europe', 'asia' => 'Asia', 'americas' => 'Americas'])])
            ->defaultSort('name')
            ->paginated([2, 5]))
        ->records(static fn (array $filters, ?string $sortColumn, string $sortDirection, ?string $search, ?array $keys): array => collect($countries)
            ->filter(static fn (array $country, string $key): bool => (($filters['region'] ?? $country['region']) === $country['region'])
                && (($search === null) || str_contains(mb_strtolower($country['name']), mb_strtolower($search)))
                && (($keys === null) || in_array($key, $keys, true)))
            ->sortBy($sortColumn ?? 'name', descending: $sortDirection === 'desc')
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
        ->dataSource(static fn (DataSource $source) => $source->only(['name', 'organization.name']));
    Panel::make('admin')->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->postJson('/admin/_data/projects', ['key' => '1', 'attributes' => ['organization.name']])->assertUnprocessable();
});

it('requires a relationship the resource allows before a source can name its values', function (): void {
    Panel::make('admin')
        ->pages([])
        ->resources([Resource::make(Project::class)->dataSource(static fn (DataSource $source) => $source->only(['organization.name']))])
        ->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->withoutExceptionHandling();

    $this->postJson('/admin/_data/projects', []);
})->throws(LogicException::class, 'needs a relationship listed in `relationships()`');

it('keeps the API and table embedding separate from data requests', function (): void {
    Panel::make('admin')->pages([])->resources([Resource::make(Project::class)->api()])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->postJson('/admin/_data/projects', [])->assertNotFound();
});

it('labels options by key when the caller may never view a standalone source\'s title', function (): void {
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

it('offers only the values and title a standalone source\'s list selects', function (): void {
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

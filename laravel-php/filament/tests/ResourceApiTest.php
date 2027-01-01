<?php

namespace Filament\Tests;

use Closure;
use Filament\Agents\ResourceTools;
use Filament\Attribute as RecordAttribute;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\QueryBuilder\Constraints\TextConstraint\Operators\EqualsOperator;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\Request as ToolRequest;
use LogicException;
use Opis\JsonSchema\Validator;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class ApiProject extends Model
{
    protected $table = 'projects';

    public function organization(): BelongsTo
    {
        return $this->belongsTo(ApiOrganization::class);
    }
}

class ApiOrganization extends Model {}

class CatalogProject extends ApiProject
{
    public string $status;
}

class ApiUser extends User implements MustVerifyEmail {}

enum ApiProjectBudget: int
{
    case Starter = 30;
    case Enterprise = 90;
}

enum ApiProjectOption: string implements HasAttribute
{
    case Status = 'status';
    case Budget = 'budget';

    public function getAttribute(): RecordAttribute
    {
        return RecordAttribute::make($this)->options(match ($this) {
            self::Status => ['1' => 'Open', '2' => 'Closed'],
            self::Budget => [ApiProjectBudget::Enterprise, ApiProjectBudget::Starter],
        });
    }
}

enum ApiProjectAttribute: string implements HasAttribute
{
    case Name = 'name';
    case Status = 'status';
    case Budget = 'budget';

    public function getAttribute(): RecordAttribute
    {
        return match ($this) {
            self::Name => RecordAttribute::make($this)->sortable()->searchable()->description('Project name'),
            self::Status => RecordAttribute::make($this)->searchable()->options(['open' => 'Open', 'closed' => 'Closed']),
            self::Budget => RecordAttribute::make($this)->sortable(),
        };
    }
}

class ApiProjectResource extends Resource
{
    protected ?string $model = ApiProject::class;

    protected string | array | Closure | null $attributes = [];

    public function configureApi(Api $api): Api
    {
        return $api->enabled()->only(['name'])->defaultList(false);
    }
}

class ResolveApiUser
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->bearerToken() === 'staff') {
            Auth::setUser(new GenericUser(['id' => 1, 'tenant' => 7]));
        }

        return $next($request);
    }
}

class AuthenticateApiUser extends ResolveApiUser implements AuthenticatesRequests {}

class VerifyMembership
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless($request->user()?->tenant === 7, 403);
        $request->attributes->set('organization', $request->user()->tenant);

        return $next($request);
    }
}

beforeEach(function (): void {
    $projects = json_decode(file_get_contents(__DIR__ . '/../../../conformance/reads.json'), true, flags: JSON_THROW_ON_ERROR)['projects'];
    DB::statement('create table projects (id integer primary key, organization_id integer, active boolean, name text, status text, budget integer)');
    DB::table('projects')->insert($projects);
});

it('applies an enabled condition on the table and API without widening the resource query', function (): void {
    $projects = Resource::make(ApiProject::class)->slug('projects')
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->attributes([Attribute::make('name')])
        ->table(Table::make()->columns([TextColumn::make('name')]))
        ->list(RecordList::make()->filters([
            Filter::make('featured')->label(static fn (Filter $filter): string => ucfirst($filter->getName()) . ' only')
                ->query(static fn (Builder $query) => $query->where('budget', '>', 85)->orWhere('name', 'Ash')),
            Filter::make('flags')->form([Checkbox::make('archived')])
                ->query(static fn (Builder $query) => $query->where('active', false)),
            Filter::make('matching')->form([Select::make('status')->multiple()->options(['open' => 'Open', 'closed' => 'Closed'])])
                ->query(static fn (Builder $query, array $data) => $query->whereIn('status', $data['status'])),
            Filter::make('cost')->form([TextInput::make('from')->integer()->required(), TextInput::make('until')->integer()->default(30)])
                ->query(static fn (Builder $query, array $data) => $query->where('budget', '>=', $data['from'])
                    ->when(filled($data['until']), static fn (Builder $query) => $query->where('budget', '<=', $data['until']))),
        ]))->api(Api::make());
    Panel::make('staff')->openApi()->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->get('/staff/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.filterDrafts.cost.until', 30)
        ->assertJsonPath('props.page.schema.0.props.total', 6);
    $this->get('/api/staff/projects?filter[matching][status][]=closed')->assertOk()->assertJsonPath('meta.total', 1);
    $this->get('/api/staff/projects?filter[matching][status][]=open&filter[matching][status][]=closed')->assertOk()->assertJsonPath('meta.total', 6);
    $this->get('/api/staff/projects?filter[matching][status][]=open&filter[matching][status]=closed')->assertBadRequest();
    $this->get('/api/staff/projects?filter[matching][status][]=bogus')->assertBadRequest();
    $this->get('/api/staff/projects?filter[flags][archived]=true')->assertOk()->assertJsonPath('meta.total', 1);
    $this->get('/api/staff/projects?filter[flags][archived]=false')->assertOk()->assertJsonPath('meta.total', 6);
    $this->postJson('/staff/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['filters' => ['flags' => ['archived' => false]]],
    ])->assertOk()->assertJsonPath('result.total', 6)->assertJsonMissingPath('result.filterIndicators');
    $this->get('/api/staff/projects?filter[featured]=true')->assertOk()->assertJsonPath('meta.total', 2);
    $this->get('/api/staff/projects?filter[featured]=false')->assertOk()->assertJsonPath('meta.total', 6);
    $this->get('/api/staff/projects?filter[featured]=maybe')->assertBadRequest();
    $this->get('/api/staff/projects?filter[cost][from]=60')->assertOk()->assertJsonPath('meta.total', 2);
    $this->postJson('/staff/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['filters' => ['cost' => ['from' => 60]]],
    ])->assertOk()->assertJsonPath('result.total', 2);
    $this->get('/api/staff/projects?filter[cost][from]=bad')->assertBadRequest();
    $this->get('/api/staff/projects?filter[cost]=1&filter[cost][from]=50')->assertBadRequest();
    $parameters = $this->get('/api/staff/openapi.json')->assertOk()->json('paths./api/staff/projects.get.parameters');
    expect(Filter::make('activeOnly')->getLabel())->toBe('Active only')
        ->and(array_column($parameters, 'name'))->toContain('filter[cost][from]', 'filter[matching][status][]');
    $this->postJson('/staff/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['filters' => ['featured' => true]],
    ])->assertOk()->assertJsonPath('result.total', 2)->assertJsonPath('result.filters.0.props.label', 'Featured only');
});

it('shares a named sort with its column and the API without publishing table sorts', function (): void {
    $calls = 0;
    $projects = Resource::make(ApiProject::class)->slug('projects')
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->attributes([Attribute::make('name')->sortable()->searchable()])
        ->table(Table::make()->columns([TextColumn::make('name'), TextColumn::make('priority')->state('Normal')])
            ->sort('internal', query: static fn (Builder $query) => $query->orderBy('status')))
        ->list(RecordList::make()
            ->sort('priority', query: static function (Builder $query, string $direction, GenericUser $user) use (&$calls): Builder {
                $calls++;
                expect($user->id)->toBe(1);

                return $query->orderByRaw('case when budget > ? then 1 else 0 end ' . $direction, [50]);
            })
            ->defaultSort('priority', 'desc'))
        ->api();
    Panel::make('staff')->openApi()->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $parameters = $this->get('/api/staff/openapi.json')->assertOk()->json('paths./api/staff/projects.get.parameters');
    $schema = collect($parameters)->firstWhere('name', 'sort')['schema'];
    expect($schema['enum'])->toEqualCanonicalizing(['priority', '-priority', 'name', '-name'])
        ->and($schema['default'])->toBe('-priority')->and($calls)->toBe(0);
    $this->get('/api/staff/projects?sort=internal')->assertBadRequest();
    $this->get('/api/staff/projects?searchTerm=Oak')->assertOk()->assertJsonPath('data.*.id', ['8', '1', '5']);
    $this->get('/api/staff/projects?sort=priority')->assertOk()->assertJsonPath('data.*.id', ['3', '4', '5', '6', '1', '8']);
    $this->postJson('/staff/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['sort' => 'priority']])
        ->assertOk()->assertJsonPath('result.columns.1.sortable', true)
        ->assertJsonPath('result.sorts', [['name' => 'internal', 'label' => 'Internal']])
        ->assertJsonPath('result.records.*.key', ['3', '4', '5', '6', '1', '8']);
    expect($calls)->toBe(3);
});

it('groups API records before sorting and preserves sparse fields and read identifiers', function (): void {
    $projects = Resource::make(ApiProject::class)->slug('projects')
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->attributes([Attribute::make('name')->sortable(), Attribute::make('status')])
        ->list(RecordList::make()->groups(['status'])->defaultGroup('status', direction: 'desc'))
        ->readIdentifierUsing(static fn (ApiProject $record): string => $record->status)
        ->api();
    Panel::make('staff')->openApi()->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $path = '/api/staff/projects';
    $operation = $this->get('/api/staff/openapi.json')->assertOk()->json("paths.{$path}.get");
    $parameter = collect($operation['parameters'])->firstWhere('name', 'groupBy');
    $schema = $operation['responses'][200]['content']['application/vnd.api+json']['schema'];
    $meta = $schema['properties']['data']['items']['properties']['meta']['properties'];
    expect($parameter['allowEmptyValue'])->toBeTrue()
        ->and($parameter['schema']['enum'])->toEqualCanonicalizing(['', 'status', '-status'])
        ->and($parameter['schema']['default'])->toBe('-status')
        ->and($meta['readIdentifier']['type'])->toBe('string')
        ->and($meta['group']['required'])->toBe(['id', 'key', 'title'])
        ->and($meta['group']['properties']['key']['type'])->toBe(['string', 'null']);

    $identifier = $this->get("{$path}/1")->assertOk()->assertJsonMissingPath('data.meta.group')->json('data.meta.readIdentifier');
    expect($identifier)->toBeString();
    $this->get("{$path}?fields[projects]=name")->assertOk()
        ->assertJsonPath('data.*.id', ['1', '3', '5', '6', '8', '4'])
        ->assertJsonPath('data.0.attributes', ['name' => 'Oak'])
        ->assertJsonPath('data.0.meta.readIdentifier', $identifier)
        ->assertJsonPath('data.0.meta.group', ['id' => 'status', 'key' => 'open', 'title' => 'open'])
        ->assertJsonPath('meta.total', 6)->assertJsonMissingPath('meta.group');
    $this->get("{$path}?groupBy=status&sort=name")->assertOk()
        ->assertJsonPath('data.*.id', ['4', '6', '3', '1', '5', '8'])
        ->assertJsonPath('data.0.meta.group.key', 'closed');
    $this->get("{$path}?groupBy=-status&sort=name")->assertOk()
        ->assertJsonPath('data.*.id', ['6', '3', '1', '5', '8', '4']);
    $this->get("{$path}?groupBy=")->assertOk()->assertJsonPath('data.*.id', ['1', '3', '4', '5', '6', '8'])
        ->assertJsonPath('data.0.meta', ['readIdentifier' => $identifier]);

    foreach (['?groupBy=-', '?groupBy=--status', '?groupBy=status,name', '?groupBy=status&groupBy=', '/1?groupBy=status'] as $suffix) {
        $this->get($path . $suffix)->assertBadRequest()->assertJsonPath('errors.0.source.parameter', 'groupBy');
    }
});

it('restricts `groupBy` and its OpenAPI choices to the caller, list and API route', function (): void {
    $projects = Resource::make(ApiProject::class)->slug('projects')
        ->attributes([
            Attribute::make('name'), Attribute::make('active'), Attribute::make('budget'),
            Attribute::make('status')->readable(static fn (GenericUser $user): bool => $user->manager),
        ])
        ->list(RecordList::make()->groups(['status', 'budget', 'name']))
        ->api(Api::make()->only(['name', 'status', 'active'])->defaultList(
            static fn (RecordList $list): RecordList => $list->groups(['status', 'budget', 'active']),
        ));
    Panel::make('staff')->openApi()->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1, 'manager' => true]));
    $path = '/api/staff/projects';
    $parameters = $this->get('/api/staff/openapi.json')->assertOk()->json("paths.{$path}.get.parameters");
    expect(array_column($parameters, 'schema', 'name')['groupBy']['enum'])->toEqualCanonicalizing(['', 'status', '-status']);
    $this->get("{$path}?groupBy=status")->assertOk()->assertJsonPath('data.0.meta.group.key', 'closed');

    foreach (['name', 'budget', 'active'] as $group) {
        $this->get("{$path}?groupBy={$group}")->assertBadRequest()->assertJsonPath('errors.0.source.parameter', 'groupBy');
    }

    $this->actingAs(new GenericUser(['id' => 2, 'manager' => false]));
    $operation = $this->get('/api/staff/openapi.json')->assertOk()->json("paths.{$path}.get");
    $schema = $operation['responses'][200]['content']['application/vnd.api+json']['schema'];
    expect(array_column($operation['parameters'], 'name'))->not->toContain('groupBy')
        ->and($schema['properties']['data']['items']['properties'])->not->toHaveKey('meta');
    $this->get($path)->assertOk()->assertJsonMissingPath('data.0.meta')->assertJsonMissingPath('data.0.attributes.status');
    $this->get("{$path}?groupBy=-status")->assertBadRequest()->assertJsonPath('errors.0.source.parameter', 'groupBy');
});

it('describes and accepts dotted API groups without exposing relationship attributes', function (): void {
    DB::statement('create table api_organizations (id integer primary key, name text)');
    DB::statement("insert into api_organizations values (7, 'North'), (9, 'South')");
    $projects = Resource::make(ApiProject::class)->slug('projects')
        ->relationships(['organization'])
        ->attributes([Attribute::make('name'), Attribute::make('organization.name')])
        ->list(RecordList::make()->defaultGroup(Group::make('organization.name')
            ->getDescriptionFromRecordUsing(static fn (string $title): string => "Team: {$title}")))
        ->api(Api::make()->defaultList(static fn (RecordList $list): RecordList => $list->paginated([5])));
    Panel::make('staff')->openApi()->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $parameters = $this->get('/api/staff/openapi.json')->assertOk()->json('paths./api/staff/projects.get.parameters');
    $schemas = array_column($parameters, 'schema', 'name');
    expect($schemas['groupBy']['enum'])->toEqualCanonicalizing(['', 'organization.name', '-organization.name'])
        ->and($schemas['fields[projects]']['items']['enum'])->toBe(['name']);
    $this->get('/api/staff/projects?groupBy=-organization.name')->assertOk()
        ->assertJsonPath('data.0.attributes', ['name' => 'Ash'])
        ->assertJsonPath('data.0.meta.group', ['id' => 'organization.name', 'key' => 'South', 'title' => 'South', 'description' => 'Team: South']);
});

function registerProjectApis(): void
{
    config(['auth.guards.api' => ['driver' => 'projects']]);
    Auth::viaRequest('projects', static fn (Request $request): ?GenericUser => $request->bearerToken() === 'guest' ? null : new GenericUser([
        'id' => 1, 'role' => $request->bearerToken(), 'tenant' => 7,
    ]));

    $resource = Resource::make(ApiProject::class)
        ->slug('projects')
        ->modifyQueryUsing(static fn (Builder $query, Request $request) => $query->where('organization_id', $request->attributes->get('organization')))
        ->authorizeResourceUsing(static fn (GenericUser $user): bool => $user->role !== 'blocked')
        ->authorizeRecordUsing(static fn (GenericUser $user, ApiProject $record): bool => ($user->role === 'manager') || ($record->status !== 'closed'))
        ->attributes([
            Attribute::make('name')->sortable(),
            Attribute::make('status'),
            Attribute::make('budget')->sortable()->readable(static fn (GenericUser $user): bool => $user->role === 'manager'),
        ])
        ->list(RecordList::make()->filters([
            TextFilter::make('cost')->attribute('budget'),
            SelectFilter::make('status')->options(['open' => 'Open', 'closed' => 'Closed']),
            QueryBuilder::make()->constraints([
                TextConstraint::make('title')->attribute('name')->operators([EqualsOperator::class]),
                TextConstraint::make('state')->attribute('status'),
                TextConstraint::make('cost')->attribute('budget')->operators([EqualsOperator::class]),
            ]),
        ]))
        ->lists([
            'summary' => RecordList::make(),
            'active' => RecordList::make()
                ->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))
                ->defaultSort('name')
                ->paginated([2, 5]),
        ]);

    $panel = static fn (string $id): Panel => Panel::make($id)
        ->openApi()
        ->apiMiddleware(['auth:api'])
        ->middleware([VerifyMembership::class])
        ->canAccessPanel(static fn (GenericUser $user): bool => $user->role !== 'outsider')
        ->pages([]);
    $office = $panel('office')->resources([$resource->api()]);
    $staff = $panel('staff')->path('internal')->resources([
        $resource->api(static fn (Api $api): Api => $api->only(['name', 'status'])->lists(['active'])
            ->attributeSchema('status', JsonSchema::string()->enum(['open', 'closed']))),
        Resource::make(ApiProject::class)->slug('table-only')->table(Table::make()->columns([TextColumn::make('name')]))->api(),
        Resource::make(ApiProject::class)
            ->slug('directory')
            ->attributes([Attribute::make('name'), Attribute::fromAttribute(ApiProjectAttribute::Budget)])
            ->list(RecordList::make()->defaultSort('budget')->paginated([2]))
            ->modifyQueryUsing(static fn (Builder $query, Request $request) => $query->where('organization_id', $request->attributes->get('organization')))
            ->table(Table::make()->columns([
                TextColumn::make('name'),
                TextColumn::make('budget')->sortable(),
            ])->defaultSort('budget')->paginated([2]))
            ->api(Api::make()->only(['name'])),
        Resource::make(CatalogProject::class)
            ->slug('catalog')
            ->modifyQueryUsing(static fn (Builder $query, Request $request) => $query->where('organization_id', $request->attributes->get('organization')))
            ->attributes(ApiProjectAttribute::class)
            ->table(Table::make()->columns([TextColumn::make('name'), TextColumn::make('budget')])->defaultSort('budget', 'desc')->paginated([10]))
            ->list(RecordList::make()->sort('status_then_name', query: static fn (Builder $query, string $direction) => $query
                ->orderBy('status', $direction)
                ->orderBy('name', $direction)))
            ->lists([
                'active' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))->paginated([2, 5]),
                'summary' => RecordList::make(),
            ])
            ->api(Api::make()
                ->recordOnly(['name', 'budget'])
                ->defaultList(static fn (RecordList $list): RecordList => $list->only(['name', 'status'])->paginated([1, 3])
                    ->paginationMode(static fn (GenericUser $user): PaginationMode => $user->role === 'manager' ? PaginationMode::Default : PaginationMode::Simple)
                    ->filters([SelectFilter::make('status')->options(['open' => 'Open'])]))
                ->lists(['active'])
                ->modifyListUsing('active', static fn (RecordList $list): RecordList => $list->only(['name'])->paginated([2, 3])
                    ->paginationMode(static fn (GenericUser $user): PaginationMode => $user->role === 'manager' ? PaginationMode::Default : PaginationMode::Cursor))
                ->modifyListUsing('summary', static fn (): never => throw new LogicException)),
    ]);
    $resource->api(false);
    $office->register();
    $staff->register();

    expect($staff->getResource('projects'))->toBe($resource)->and($office->getResource('projects'))->toBe($resource);
}

it('keeps route changes on the panel that registered them and resets each selection independently', function (): void {
    $calls = 0;
    $projects = Resource::make(ApiProject::class)->slug('projects')
        ->attributes([Attribute::make('name'), Attribute::make('status')])
        ->table(Table::make()->columns([TextColumn::make('name'), TextColumn::make('status')])->paginated([2]))
        ->lists(['active' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))]);
    $api = Api::make()->recordOnly([])->lists(['active'])
        ->defaultList(static function (RecordList $list, GenericUser $user) use (&$calls): void {
            $calls++;
            $list->only(['name'])->paginated([1])->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', $user->tenant));
        })
        ->modifyListUsing('active', static fn (RecordList $list): RecordList => $list->only([]));
    Panel::make('staff')->resources([$projects->api($api)])
        ->pages([Page::make('overview')->content([$projects->getTable()])])->register();
    Panel::make('office')->resources([$projects->api($api->recordOnly(null)->defaultList()->modifyListUsing('active', null))])->register();

    $this->actingAs(new GenericUser(['id' => 1, 'tenant' => 9]));
    $this->get('/api/staff/projects/1')->assertOk()->assertJsonPath('data.attributes', []);
    $this->get('/api/staff/projects/lists/active')->assertOk()->assertJsonPath('data.0.attributes', []);
    $this->get('/api/office/projects/1')->assertOk()->assertJsonPath('data.attributes', ['name' => 'Oak', 'status' => 'open']);
    $this->get('/api/office/projects/lists/active')->assertOk()->assertJsonPath('data.0.attributes.status', 'open');
    $this->get('/api/office/projects')->assertOk()->assertJsonPath('meta.perPage', 10);
    expect($calls)->toBe(0);

    $this->get('/api/staff/projects')->assertOk()->assertJsonPath('data.0.attributes', ['name' => 'Ash'])->assertJsonPath('meta.total', 1);
    expect($calls)->toBe(1);
    $this->actingAs(new GenericUser(['id' => 2, 'tenant' => 7]));
    $this->get('/api/staff/projects')->assertOk()->assertJsonPath('data.0.attributes', ['name' => 'Oak'])->assertJsonPath('meta.total', 6);
    $this->postJson('/staff/overview', ['component' => 'projects', 'method' => 'getRecords'])
        ->assertOk()->assertJsonPath('result.paginationPageOptions', [2])
        ->assertJsonPath('result.records.0.cells.1.props.state', 'open')->assertJsonPath('result.total', 7);
    expect($projects->find(1)->attributes)->toBe(['name' => 'Oak', 'status' => 'open'])
        ->and($projects->paginate()->perPage())->toBe(2)
        ->and($projects->paginate(list: 'active')->first()->attributes)->toBe(['name' => 'Oak', 'status' => 'open'])
        ->and($calls)->toBe(2);
});

it('keeps explicit named list limits when customizing a headless API and resolves dynamic options once', function (): void {
    $calls = ['filters' => 0, 'options' => 0, 'sizes' => 0, 'queries' => 0];
    $list = RecordList::make()->only(['name', 'status'])->sorts(['name'])
        ->paginated(static function () use (&$calls): array {
            $calls['sizes']++;

            return [2, 5];
        })
        ->filters(static function () use (&$calls): array {
            $calls['filters']++;

            return [
                TextFilter::make('alias')->attribute('name'),
                SelectFilter::make('status')->options(static function () use (&$calls): array {
                    $calls['options']++;

                    return ['open' => 'Open'];
                }),
            ];
        });
    $active = static function (Builder $query) use (&$calls): void {
        $calls['queries']++;
        $query->where('active', true);
    };
    $api = Api::make()->lists(['active'])->recordOnly(['budget', 'name'])->only(['name', 'status'])
        ->modifyListUsing('active', static fn (RecordList $list): RecordList => $list
            ->only(['name', 'status', 'budget'])->sorts(['name', 'status'])->paginated([2, 3])
            ->modifyQueryUsing($active)
            ->filters(static fn (array $filters): array => [
                $filters[0]->attribute('status'),
                SelectFilter::make('status')->options(['open' => 'Open', 'closed' => 'Closed']),
                TextFilter::make('name'),
            ]));
    $projects = Resource::make(ApiProject::class)->slug('projects')->list(null)->lists(['active' => $list])
        ->attributes([Attribute::make('name')->sortable(), Attribute::make('status')->sortable(), Attribute::make('budget')]);
    Panel::make('staff')->openApi()->resources([$projects->api($api)])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/staff/projects')->assertNotFound();
    $this->get('/api/staff/projects/1')->assertOk()->assertJsonPath('data.attributes', ['name' => 'Oak']);

    $path = '/api/staff/projects/lists/active';
    $parameters = $this->get('/api/staff/openapi.json')->assertOk()->json("paths.{$path}.get.parameters");
    $schemas = array_column($parameters, 'schema', 'name');
    expect($schemas['filter[status]']['enum'])->toBe(['open'])
        ->and($schemas)->not->toHaveKeys(['filter[alias]', 'filter[name]'])
        ->and($schemas['sort']['enum'])->toBe(['name', '-name'])
        ->and($schemas['page[size]']['enum'])->toBe([2])
        ->and($calls)->toBe(['filters' => 1, 'options' => 1, 'sizes' => 1, 'queries' => 0]);

    $this->get($path)->assertOk()->assertJsonPath('meta.total', 6);
    expect($calls)->toBe(['filters' => 2, 'options' => 1, 'sizes' => 2, 'queries' => 1]);
    $this->get($path . '?filter[status]=closed')->assertBadRequest();
    expect($calls['options'])->toBe(2);

    foreach (['filter[alias]=open', 'filter[name]=Ash', 'page[size]=3', 'sort=status'] as $query) {
        $this->get("{$path}?{$query}")->assertBadRequest();
    }

    $api->only(null);
    expect($projects->paginateForApi($api, 'active')[0]->first()->attributes)->toBe(['name' => 'Oak', 'status' => 'open']);
});

it('omits a query builder when the API and source filter kinds differ', function (): void {
    $projects = Resource::make(ApiProject::class)->slug('projects')
        ->attributes([Attribute::make('name')])
        ->list(RecordList::make()->filters([
            QueryBuilder::make('rules')->constraints([TextConstraint::make('name')]), Filter::make('active'),
        ]))->api(Api::make()->defaultList(static fn (RecordList $list): RecordList => $list->filters([
            Filter::make('rules'), QueryBuilder::make('active'),
        ])));
    Panel::make('staff')->openApi()->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $parameters = $this->get('/api/staff/openapi.json')->assertOk()->json('paths./api/staff/projects.get.parameters');
    expect(array_column($parameters, 'name'))->not->toContain('filter[active]', 'filter[rules]');
    $this->get('/api/staff/projects?filter[active]=1')->assertBadRequest();
    $this->get('/api/staff/projects?' . http_build_query(['filter' => ['rules' => json_encode([
        'boolean' => 'and', 'rules' => [['constraint' => 'name', 'operator' => 'equals', 'settings' => ['text' => 'Oak']]],
    ], JSON_THROW_ON_ERROR)]]))->assertBadRequest();
});

it('retains custom comparisons on both the source and the API filters', function (bool $customizeApi): void {
    $name = new class('name') extends TextFilter
    {
        public function resolveValue(mixed $value): ?string
        {
            return $value === 'Ash' ? 'Oak' : null;
        }
    };
    $status = new class('status') extends SelectFilter
    {
        public function resolveValue(mixed $value): ?string
        {
            return $value === 'closed' ? null : parent::resolveValue($value);
        }
    };
    $custom = [$name, $status->options(['open' => 'Open', 'closed' => 'Closed'])];
    $standard = [TextFilter::make('name'), SelectFilter::make('status')->options(['closed' => 'Closed'])];
    $projects = Resource::make(ApiProject::class)->slug('projects')
        ->attributes([Attribute::make('name'), Attribute::make('status')])
        ->list(RecordList::make()->filters($customizeApi ? $standard : $custom))
        ->api(Api::make()->defaultList(static fn (RecordList $list): RecordList => $list->filters($customizeApi ? $custom : $standard)));
    Panel::make('staff')->openApi()->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/staff/projects?filter[name]=Ash')->assertOk()->assertJsonPath('data.0.attributes.name', $customizeApi ? 'Ash' : 'Oak');
    $this->get('/api/staff/projects?filter[name]=Oak')->assertBadRequest();
    $this->get('/api/staff/projects?filter[status]=closed')->assertBadRequest();
    $this->get('/api/staff/projects?filter[status]=open')->assertBadRequest();
    $parameters = $this->get('/api/staff/openapi.json')->assertOk()->json('paths./api/staff/projects.get.parameters');
    expect(array_column($parameters, 'name'))->not->toContain('filter[status]');
})->with([true, false]);

it('compares distinct filter codes exactly and documents only shared choices from custom getters', function (): void {
    $source = new class('name') extends TextFilter
    {
        public string $code = '010';

        public function resolveValue(mixed $value): ?string
        {
            return $value === $this->code ? $this->code : null;
        }
    };
    $override = clone $source;
    $override->code = '10';
    $status = new class('status') extends SelectFilter
    {
        public function getOptions(): array
        {
            return ['open' => 'Open', 'closed' => 'Closed'];
        }
    };
    $projects = Resource::make(ApiProject::class)->slug('projects')
        ->attributes([Attribute::make('name'), Attribute::make('status')])
        ->list(RecordList::make()->filters([$source, $status]))
        ->api(Api::make()->defaultList(static fn (RecordList $list): RecordList => $list->filters([
            $override, SelectFilter::make('status')->options(['open' => 'Open', 'draft' => 'Draft']),
        ])));
    Panel::make('staff')->openApi()->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/staff/projects?filter[name]=10')->assertBadRequest();
    $this->get('/api/staff/projects?filter[status]=closed')->assertBadRequest();
    $this->get('/api/staff/projects?filter[status]=draft')->assertBadRequest();
    $parameters = $this->get('/api/staff/openapi.json')->assertOk()->json('paths./api/staff/projects.get.parameters');
    expect(array_column($parameters, 'schema', 'name')['filter[status]']['enum'])->toBe(['open']);
});

it('validates free-form numeric comparisons and skips schema queries for a finite API selection', function (): void {
    DB::statement('alter table projects add column rating float4');
    $projects = Resource::make(ApiProject::class)->slug('projects')
        ->attributes([Attribute::make('budget'), Attribute::make('rating')])
        ->table(Table::make()->columns([TextColumn::make('budget'), TextColumn::make('rating')]))
        ->list(RecordList::make()->filters([TextFilter::make('cost')->attribute('budget'), TextFilter::make('rating')]))
        ->api(Api::make()->defaultList(static fn (RecordList $list): RecordList => $list->filters([
            SelectFilter::make('cost')->attribute('budget')->options([50 => 'Fifty']),
        ])));
    Panel::make('staff')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $read = fn (array $filters) => $this->postJson('/staff/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['filters' => $filters],
    ]);
    $read(['cost' => 1.5])->assertUnprocessable();
    $read(['cost' => true])->assertUnprocessable();
    $read(['rating' => '1e50'])->assertUnprocessable();
    $read(['rating' => '1e-50'])->assertUnprocessable();
    $read(['rating' => '1.5'])->assertOk();

    DB::enableQueryLog();
    $this->get('/api/staff/projects?filter[cost]=50')->assertOk()->assertJsonPath('data.0.id', '3');
    expect(DB::getQueryLog())->toHaveCount(2);
});

it('resolves dynamic resource filters only once per API operation', function (): void {
    $projects = new class(ApiProject::class) extends Resource
    {
        public int $calls = 0;

        public function configureList(RecordList $list): RecordList
        {
            $filters = $list->getFilters();

            return $list->filters(function () use ($filters): array {
                $this->calls++;

                return $filters;
            });
        }
    };
    $loads = 0;
    $status = SelectFilter::make('status')->options(static function () use (&$loads): array {
        $loads++;

        return ['closed' => 'Closed'];
    });
    $projects->slug('projects')->attributes([Attribute::make('status')])
        ->list(RecordList::make()->filters([$status]))
        ->api(Api::make()->defaultList(static fn (RecordList $list): RecordList => $list->filters(static fn (array $filters): array => $filters)));
    Panel::make('staff')->openApi()->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/staff/projects?filter[status]=closed')->assertOk()->assertJsonPath('meta.total', 1);
    expect($projects->calls)->toBe(1)->and($loads)->toBe(1);
    $this->get('/api/staff/openapi.json')->assertOk();
    expect($projects->calls)->toBe(2)->and($loads)->toBe(2);
});

it('requires an API modifier to adjust the supplied list rather than replace its restrictions', function (): void {
    $projects = Resource::make(ApiProject::class)->attributes([Attribute::make('budget')])->list(RecordList::make()->only([]));
    $api = Api::make()->defaultList(static fn () => new class extends RecordList
    {
        public function getOnly(): array
        {
            return ['budget'];
        }
    });

    $projects->paginateForApi($api);
})->throws(LogicException::class, 'Modify the supplied');

it('ignores table page defaults when customizing the API', function (): void {
    $projects = Resource::make(ApiProject::class)
        ->attributes(ApiProjectAttribute::class)
        ->table(Table::make()->columns([TextColumn::make('name')])->paginated([5, 10])->defaultPaginationPageOption(5))
        ->list(RecordList::make()->paginated(static fn () => null));
    $api = Api::make()->defaultList(static fn (RecordList $list): RecordList => $list->paginated([25, 50]));
    expect($projects->paginateForApi($api)[0]->perPage())->toBe(25);

    $api->defaultList(static fn (RecordList $list): RecordList => $list->paginated([25, 50])->defaultPaginationPageOption(50));
    expect($projects->paginateForApi($api)[0]->perPage())->toBe(50)
        ->and($projects->paginate()->perPage())->toBe(5);
});

it('searches for literal phrases and limits the number and length of terms', function (): void {
    registerProjectApis();
    DB::table('projects')->where('id', 1)->update(['name' => 'Oak 0%_']);
    $search = fn (string $term) => $this->withToken('manager')->get('/api/staff/catalog?searchTerm=' . urlencode($term));

    foreach (['0', '_', '%', '"oak  0"'] as $term) {
        $search($term)->assertOk()->assertJsonPath('meta.total', 1);
    }

    $search(str_repeat('oak ', 50))->assertOk()->assertJsonPath('meta.total', 3);
    $search(str_repeat('oak ', 51))->assertOk()->assertJsonPath('meta.total', 0);
    $search(str_repeat('é', 1000))->assertOk();
    $search(str_repeat('é', 1001))->assertBadRequest();
    $search("oak\0")->assertBadRequest();
});

it('offers only the list’s allowed searches independently of the selected response fields', function (): void {
    $projects = Resource::make(ApiProject::class)->slug('projects')->attributes(ApiProjectAttribute::class)
        ->list(RecordList::make()->searchable(['status'])->individuallySearchable(['name', 'budget']))
        ->api(Api::make()->only(['name', 'status']));
    Panel::make('staff')->openApi()->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/staff/projects?searchTerm=oak')->assertOk()->assertJsonPath('meta.total', 0);
    $this->get('/api/staff/projects?searchTerm=open&columnSearches[name]=elm&fields[projects]=status')
        ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.attributes', ['status' => 'open']);
    expect($projects->paginate(search: 'open', columnSearches: ['name' => 'elm'])->total())->toBe(1)
        ->and($projects->paginate(search: 'closed', columnSearches: ['name' => 'elm'])->total())->toBe(0);

    foreach (['columnSearches[status]=open', 'columnSearches[budget]=60', 'columnSearches[name]=oak&columnSearches[name]=elm', 'columnSearches[name]=' . str_repeat('a', 1001)] as $invalid) {
        $this->get('/api/staff/projects?' . $invalid)->assertBadRequest();
    }
    $parameters = $this->get('/api/staff/openapi.json')->assertOk()->json('paths./api/staff/projects.get.parameters');
    expect(array_column($parameters, 'name'))->toContain('searchTerm', 'columnSearches[name]')->not->toContain('columnSearches[budget]', 'columnSearches[status]');
});

it('keeps custom lookups and manual search settings when replacing the enum', function (): void {
    $projects = new class(ApiProject::class) extends Resource
    {
        public function find(int | string $key, ?array $only = null): ?Record
        {
            return ((int) $key === 1) ? null : parent::find($key, $only);
        }
    };
    $projects->slug('projects')->attributes(ApiProjectAttribute::class)
        ->attributes([
            Attribute::fromAttribute(ApiProjectAttribute::Name)->searchable(false),
            Attribute::make('status')->searchable(static fn (GenericUser $user): bool => $user->id === 1),
        ])->api();
    Panel::make('staff')->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/staff/projects/1')->assertNotFound();
    $this->get('/api/staff/projects/3')->assertOk()->assertJsonPath('data.attributes', ['name' => 'Elm', 'status' => 'open']);
    $this->get('/api/staff/projects?searchTerm=oak')->assertOk()->assertJsonPath('meta.total', 0);
    $this->get('/api/staff/projects?searchTerm=closed')->assertOk()->assertJsonPath('meta.total', 1);
    $this->actingAs(new GenericUser(['id' => 2]));
    $this->get('/api/staff/projects?searchTerm=closed')->assertBadRequest();
});

it('describes only the caller’s API routes and selections without reading projects', function (): void {
    registerProjectApis();
    DB::enableQueryLog();

    foreach (json_decode(file_get_contents(__DIR__ . '/../../../conformance/openapi.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
        Auth::forgetGuards();
        $response = $this->withToken($case['caller'])->getJson("/api/{$case['panel']}/openapi.json")->assertStatus($case['status']);

        if ($case['status'] !== 200) {
            continue;
        }

        $response->assertHeader('Content-Type', 'application/json')->assertJsonPath('openapi', '3.1.0');
        expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
        $paths = $response->json('paths');
        expect(array_keys($paths))->toEqualCanonicalizing(array_keys($case['paths']));

        foreach ($case['paths'] as $path => $expected) {
            $operation = $paths[$path]['get'];
            $parameters = array_column($operation['parameters'], column_key: null, index_key: 'name');
            $schema = $operation['responses'][200]['content']['application/vnd.api+json']['schema'];
            $data = $schema['properties']['data'];
            $record = $data['items'] ?? $data;
            $type = $record['properties']['type']['const'];
            $fields = "fields[{$type}]";
            expect(array_keys($record['properties']['attributes']['properties']))->toBe($expected['fields'])
                ->and($parameters[$fields]['schema']['items']['enum'])->toBe($expected['fields']);

            if (! isset($expected['sizes'])) {
                expect(array_keys($parameters))->toEqualCanonicalizing(['key', $fields]);

                continue;
            }

            $names = [$fields, 'page[number]', 'page[size]'];

            if ($expected['search'] ?? false) {
                $names[] = 'searchTerm';
                expect($parameters['searchTerm']['schema'])->toBe(['type' => 'string', 'maxLength' => 1000]);
            }

            $properties = $record['properties']['attributes']['properties'];

            foreach ($expected['description'] ?? [] as $name => $description) {
                expect($properties[$name]['description'])->toBe($description);
            }

            foreach ($expected['enum'] ?? [] as $name => $values) {
                expect($properties[$name]['enum'])->toBe($values);
            }

            foreach ($expected['filters'] ?? [] as $name => $options) {
                $names[] = "filter[{$name}]";
                expect($parameters["filter[{$name}]"]['schema']['enum'] ?? null)->toBe($options);
            }

            if (isset($expected['queryBuilder'])) {
                $names[] = 'filter[queryBuilder]';
                $parameter = $parameters['filter[queryBuilder]'];
                expect($parameter['content']['application/json']['schema']['type'])->toBe('object')
                    ->and($parameter['x-constraints'])->toEqual($expected['queryBuilder']);
            }

            if (isset($expected['sort'])) {
                $names[] = 'sort';
            }

            expect(array_keys($parameters))->toEqualCanonicalizing($names)
                ->and($parameters['sort']['schema']['enum'] ?? null)->toBe($expected['sort'] ?? null)
                ->and($parameters['sort']['schema']['default'] ?? null)->toBe($expected['defaultSort'] ?? null)
                ->and($parameters['page[size]']['schema']['enum'])->toBe($expected['sizes'])
                ->and($parameters['page[size]']['schema']['default'])->toBe($expected['defaultSize']);
        }
    }

    expect(DB::getQueryLog())->toBeEmpty();
});

it('describes typed properties and backed enum casts independently of the table', function (): void {
    $model = new class extends ApiProject
    {
        public string $name;

        public ?string $status;

        protected $casts = ['budget' => ApiProjectBudget::class];
    };
    $resource = Resource::make($model::class)->slug('projects')
        ->attributes(ApiProjectAttribute::class)
        ->table(Table::make()->columns([TextColumn::make('status')]))
        ->api();
    Panel::make('staff')->openApi()->resources([$resource])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $operation = $this->get('/api/staff/openapi.json')->assertOk()->json('paths./api/staff/projects.get');
    $data = $operation['responses'][200]['content']['application/vnd.api+json']['schema']['properties']['data'];
    expect($data['items']['properties']['attributes']['properties'])->toBe([
        'name' => ['type' => 'string', 'description' => 'Project name'],
        'status' => ['type' => ['string', 'null'], 'enum' => ['open', 'closed', null]],
        'budget' => ['type' => ['integer', 'null'], 'enum' => [30, 90, null]],
    ]);
});

it('describes option values in the record type rather than their PHP array indexes', function (): void {
    $model = new class extends ApiProject
    {
        protected $casts = ['status' => 'string', 'budget' => 'integer'];
    };
    $resource = Resource::make($model::class)->slug('projects')->attributes(ApiProjectOption::class)->api();
    Panel::make('staff')->openApi()->resources([$resource])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $operation = $this->get('/api/staff/openapi.json')->assertOk()->json('paths./api/staff/projects/{key}.get');
    $data = $operation['responses'][200]['content']['application/vnd.api+json']['schema']['properties']['data'];
    expect($data['properties']['attributes']['properties'])->toBe([
        'status' => ['type' => ['string', 'null'], 'enum' => ['1', '2', null]],
        'budget' => ['type' => ['integer', 'null'], 'enum' => [90, 30, null]],
    ]);
});

it('keeps documentation opt-in and separate from enabling reads', function (): void {
    Panel::make('staff')->resources([ApiProjectResource::class])->register();
    Panel::make('office')->openApi()->openApi(false)->register();
    Panel::make('directory')->openApi()->resources([Resource::make(ApiProject::class)])->register();

    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/staff/openapi.json')->assertNotFound();
    $this->get('/api/office/openapi.json')->assertNotFound();
    $this->get('/api/directory/openapi.json')->assertOk()->assertSee('"paths":{}', false);
    $this->get('/api/directory/api-projects')->assertNotFound();
});

it('uses the registered domain and URI templates for grouped API routes', function (): void {
    Route::domain('{workspace}.example.test')->prefix('org/{organization:slug}')->name('org.')->group(static function (): void {
        Panel::make('staff')->openApi()->resources([ApiProjectResource::class])->register();
    });

    $this->actingAs(new GenericUser(['id' => 1]));
    $response = $this->getJson('https://studio.example.test:8443/org/design/api/staff/openapi.json')->assertOk();
    $response->assertJsonPath('servers.0.url', 'https://{workspace}.example.test:8443')
        ->assertJsonPath('servers.0.variables.workspace.default', 'studio');
    $parameters = $response->json('paths./org/{organization}/api/staff/api-projects/{key}.get.parameters');
    expect(array_column($parameters, 'name'))->toBe(['organization', 'key']);
});

it('isolates nested schema changes across operations and requests', function (): void {
    $option = (object) ['code' => 'open'];
    $resource = Resource::make(ApiProject::class)->slug('projects')
        ->attributes([Attribute::make('status'), Attribute::make('name')])
        ->api(Api::make()->attributeSchema('status', JsonSchema::object()->enum([$option])));
    $option->code = 'changed';

    Panel::make('staff')->resources([$resource])->openApi()
        ->modifyOpenApiUsing(static function (array $document): array {
            if (auth()->id() === 1) {
                $properties = &$document['paths']['/api/staff/projects/{key}']['get']['responses'][200]['content']['application/vnd.api+json']['schema']['properties']['data']['properties']['attributes']['properties'];
                $properties['status']['enum'][0]['code'] = 'private';
                $properties['name']['description'] = 'Private name';
            }

            return $document;
        })->register();

    foreach ([1, 2] as $id) {
        $paths = $this->actingAs(new GenericUser(['id' => $id]))->getJson('/api/staff/openapi.json')->assertOk()->json('paths');
        $show = $paths['/api/staff/projects/{key}']['get']['responses'][200]['content']['application/vnd.api+json']['schema']['properties']['data'];
        $index = $paths['/api/staff/projects']['get']['responses'][200]['content']['application/vnd.api+json']['schema']['properties']['data']['items'];

        expect($show['properties']['attributes']['properties']['status']['enum'][0]['code'])->toBe($id === 1 ? 'private' : 'open')
            ->and($show['properties']['attributes']['properties']['name']['description'] ?? null)->toBe($id === 1 ? 'Private name' : null)
            ->and($index['properties']['attributes']['properties']['status']['enum'][0]['code'])->toBe('open');
    }
});

it('describes and validates cursors for the requested API list independently of the table', function (): void {
    $projects = Resource::make(ApiProject::class)->slug('projects')
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->attributes([Attribute::make('name')->sortable()->searchable(), Attribute::make('status')])
        ->table(Table::make()->columns([TextColumn::make('name')->sortable(), TextColumn::make('status')])
            ->paginationMode(PaginationMode::Simple))
        ->lists(['recent' => RecordList::make()->paginated([2, 5])->paginationMode(PaginationMode::Cursor)
            ->groups(['status'])
            ->individuallySearchable(['status'])
            ->filters([SelectFilter::make('status')->options(['open' => 'Open', 'closed' => 'Closed'])])])
        ->api(Api::make()->lists(['recent']));
    Panel::make('staff')->openApi()->resources([$projects])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/staff/projects')->assertOk()->assertJsonPath('meta.total', 6);

    $path = '/api/staff/projects/lists/recent';
    $operation = $this->get('/api/staff/openapi.json')->assertOk()->json("paths.{$path}.get");
    $schema = $operation['responses'][200]['content']['application/vnd.api+json']['schema'];
    expect(array_column($operation['parameters'], 'name'))->toContain('page[cursor]')->not->toContain('page[number]', 'groupBy')
        ->and($schema['properties']['meta']['required'])->toBe(['perPage', 'previousCursor', 'nextCursor']);
    $this->get("{$path}?groupBy=status")->assertBadRequest()->assertJsonPath('errors.0.source.parameter', 'groupBy');

    $url = $path . '?filter[status]=open&sort=name&fields[projects]=status';
    $cursor = $this->get($url)->assertOk()->assertJsonMissingPath('meta.total')->assertJsonMissingPath('meta.page')
        ->assertJsonPath('data.0.attributes', ['status' => 'open'])->assertJsonPath('data.1.id', '3')->json('meta.nextCursor');
    $this->get("{$url}&page[cursor]={$cursor}")->assertOk()->assertJsonPath('data.0.id', '1')->assertJsonPath('data.1.id', '5');
    $this->get("{$path}?sort=name&page[cursor]={$cursor}")->assertBadRequest();
    $this->get("{$url}&searchTerm=Oak&page[cursor]={$cursor}")->assertBadRequest()->assertJsonPath('errors.0.source.parameter', 'page[cursor]');
    $this->get("{$url}&columnSearches[status]=open&page[cursor]={$cursor}")->assertBadRequest()->assertJsonPath('errors.0.source.parameter', 'page[cursor]');
    $next = $this->get("{$url}&columnSearches[status]=open")->assertOk()->json('meta.nextCursor');
    $this->get("{$url}&columnSearches[status]=open&page[cursor]={$next}")->assertOk()->assertJsonPath('data.0.id', '1');
    $this->get("{$url}&page[size]=5&page[cursor]={$cursor}")->assertBadRequest();
    $this->actingAs(new GenericUser(['id' => 2]))->get("{$url}&page[cursor]={$cursor}")->assertBadRequest();
});

it('only advertises page sizes the HTTP API accepts', function (): void {
    $resource = Resource::make(ApiProject::class)->slug('projects')
        ->attributes([])
        ->list(RecordList::make()->paginated([4294967296, 5, 5]))
        ->lists(['large' => RecordList::make()->paginated([4294967296])])
        ->api(Api::make()->lists(['large']));
    Panel::make('staff')->resources([$resource])->openApi()->register();

    $paths = $this->actingAs(new GenericUser(['id' => 1]))->getJson('/api/staff/openapi.json')->assertOk()->json('paths');
    $default = array_column($paths['/api/staff/projects']['get']['parameters'], 'schema', 'name');
    $large = array_column($paths['/api/staff/projects/lists/large']['get']['parameters'], 'schema', 'name');
    expect($default['page[size]'])->toBe(['type' => 'integer', 'enum' => [5]])
        ->and($default['page[number]']['maximum'])->toBe(4294967295)
        ->and(array_keys($large))->toBe(['page[number]'])
        ->and($large['page[number]']['maximum'])->toBe(2147483647);
});

it('resolves inferred attributes, list overrides and the document modifier for each caller', function (): void {
    $model = new class extends Model
    {
        protected $table = 'projects';

        protected $hidden = ['budget'];

        protected $casts = ['active' => 'boolean', 'name' => 'integer'];

        public function getNameAttribute(string $value): string
        {
            return strtoupper($value);
        }
    };
    $status = JsonSchema::string()->enum(['open', 'closed']);
    $resource = Resource::make($model::class)->slug('projects')
        ->attributes([Attribute::make('name'), Attribute::make('status'), Attribute::make('active'), Attribute::make('budget')])
        ->list(RecordList::make()->filters([
            SelectFilter::make('enabled')->attribute('active')->options(static fn (GenericUser $user): array => $user->id === 1 ? [0 => 'No', 1 => 'Yes'] : []),
        ]))
        ->lists(['names' => RecordList::make()->only(['name'])])
        ->api(Api::make()->record(false)->lists(['names'])
            ->attributeSchema('status', $status)
            ->attributeSchema('active', JsonSchema::integer())->attributeSchema('active', null)
            ->attributeSchema('budget', JsonSchema::integer())
            ->attributeSchema('missing', JsonSchema::string()));
    $status->enum(['other']);

    Panel::make('staff')->openApi()->resources([$resource])
        ->modifyOpenApiUsing(static function (array $document): array {
            $document['info']['version'] = '2.0.0';

            if (auth()->id() === 1) {
                $document['components']['securitySchemes']['token'] = ['type' => 'http', 'scheme' => 'bearer'];
                $document['security'] = [['token' => []]];
            }

            return $document;
        })->register();

    $this->get('/api/staff/openapi.json')->assertUnauthorized()->assertHeaderMissing('Location');

    foreach ([1, 2] as $id) {
        $this->actingAs(new GenericUser(['id' => $id]));
        $document = $this->get('/api/staff/openapi.json')->assertOk()->assertJsonPath('info.version', '2.0.0')->json();
        $paths = $document['paths'];
        $index = $paths['/api/staff/projects']['get'];
        $parameters = array_column($index['parameters'], 'schema', 'name');
        $data = $index['responses'][200]['content']['application/vnd.api+json']['schema']['properties']['data'];

        expect(array_keys($paths))->toBe(['/api/staff/projects', '/api/staff/projects/lists/names'])
            ->and($data['items']['properties']['attributes']['properties'])->toEqual([
                'name' => [], 'status' => ['type' => 'string', 'enum' => ['open', 'closed']], 'active' => ['type' => ['boolean', 'null']],
            ])
            ->and($parameters['filter[enabled]']['enum'] ?? null)->toBe($id === 1 ? ['0', '1'] : null)
            ->and($document['security'] ?? null)->toBe($id === 1 ? [['token' => []]] : null)
            ->and(json_encode($paths['/api/staff/projects/lists/names']))->not->toContain('active', 'enabled', 'closed');
    }
});

it('describes JSON:API records, sparse lists and errors with schemas that match the HTTP responses', function (): void {
    registerProjectApis();
    $document = $this->withToken('manager')->getJson('/api/staff/openapi.json')->assertOk()->getData();
    $validator = new Validator;

    foreach (['/api/staff/projects/{key}', '/api/staff/projects', '/api/staff/projects/lists/active'] as $path) {
        $responses = $document->paths->{$path}->get->responses;
        $url = str_replace('{key}', '3', $path);
        $schema = $responses->{'200'}->content->{'application/vnd.api+json'}->schema;
        $response = $this->get($url)->assertOk()->getData();
        expect($validator->validate($response, $schema)->isValid())->toBeTrue()
            ->and($validator->validate($this->get($url . '?fields[projects]=')->assertOk()->getData(), $schema)->isValid())->toBeTrue();
        $record = is_array($response->data) ? $response->data[0] : $response->data;
        $record->attributes->status = 'unknown';
        expect($validator->validate($response, $schema)->isValid())->toBeFalse();

        $error = $this->get($url . '?sort=budget')->assertBadRequest()->getData();
        expect($responses->{'400'}->content->{'application/vnd.api+json'}->schema->{'$ref'})->toBe('#/components/schemas/Errors')
            ->and($validator->validate($error, $document->components->schemas->Errors)->isValid())->toBeTrue();
    }
});

it('serves only the selected reads through the API guard and panel middleware', function (): void {
    registerProjectApis();
    $this->get('/internal/projects')->assertNotFound();
    $this->postJson('/api/staff/projects')->assertStatus(405);

    foreach (json_decode(file_get_contents(__DIR__ . '/../../../conformance/api-reads.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
        Auth::forgetGuards();
        $path = $case['path'];

        if (isset($case['queryBuilder'])) {
            $path .= '?filter[queryBuilder]=' . rawurlencode(json_encode($case['queryBuilder'], JSON_THROW_ON_ERROR));
        }

        $response = $this->withToken($case['caller'] ?? 'manager')->get($path, array_filter([
            'Accept' => $case['accept'] ?? 'application/vnd.api+json',
            'Content-Type' => $case['contentType'] ?? null,
        ]))->assertStatus($case['status']);

        if ($case['unmatched'] ?? false) {
            continue;
        }

        $response->assertHeader('Content-Type', 'application/vnd.api+json');
        expect($response->headers->all('Vary'))->toContain('Accept');

        if (isset($case['json'])) {
            $response->assertExactJson($case['json']);
        } elseif (isset($case['field'])) {
            $response->assertExactJson(['errors' => [[
                'status' => '400', 'title' => 'Invalid selection.', 'source' => ['parameter' => $case['field']],
            ]]]);
        } elseif ($case['status'] >= 400) {
            $response->assertExactJson(['errors' => [[
                'status' => (string) $case['status'], 'title' => HttpResponse::$statusTexts[$case['status']],
            ]]]);
        }
    }

    Auth::forgetGuards();
    $this->withToken('guest')->get('/api/staff/projects')->assertUnauthorized()->assertHeader('Content-Type', 'application/vnd.api+json');
});

it('offers agent tools that read exactly what the same caller reads through the API', function (): void {
    registerProjectApis();
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/agent-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    $tools = function (string $panel, string $caller, array $resources): array {
        Auth::forgetGuards();
        $this->actingAs(new GenericUser(['id' => 1, 'role' => $caller, 'tenant' => 7]));

        return ResourceTools::make($resources)->getTools($panel);
    };
    $find = static fn (array $tools, string $name): Tool => collect($tools)->first(static fn (Tool $tool): bool => $tool->name() === $name);
    $resources = ['projects' => ['read', 'list'], 'catalog' => ['read', 'list']];

    foreach ($cases['offered'] as $case) {
        expect(array_map(static fn (Tool $tool): string => $tool->name(), $tools($case['panel'], $case['caller'], $case['resources'])))->toBe($case['tools']);
    }

    foreach ($cases['arguments'] as $case) {
        $schema = new ObjectSchema($find($tools($case['panel'], 'manager', $resources), $case['tool'])->schema(new JsonSchemaTypeFactory))->toSchema();
        expect(array_keys($schema['properties']))->toBe($case['properties']);

        foreach (['filter', 'page'] as $group) {
            if (isset($case[$group])) {
                expect(array_keys($schema['properties'][$group]['properties']))->toBe($case[$group]);
            }
        }
    }

    foreach ($cases['calls'] as $case) {
        $caller = $case['caller'] ?? 'manager';
        $result = $find($tools($case['panel'], $caller, $resources), $case['tool'])->handle(new ToolRequest($case['arguments']));
        Auth::forgetGuards();

        expect(json_decode($result, true, flags: JSON_THROW_ON_ERROR))->toBe($this->withToken($caller)->get($case['path'])->json(), $case['path']);
    }
});

it('reserves `id` and `type` for resource identity without changing direct reads or list selections', function (): void {
    DB::statement('alter table projects add column type text');
    DB::statement('alter table projects add column _private text');
    DB::table('projects')->where('id', 3)->update(['type' => 'brief', '_private' => 'internal']);
    $resource = Resource::make(ApiProject::class)
        ->slug('projects')
        ->attributes([Attribute::make('id'), Attribute::make('type')->sortable(), Attribute::make('_private'), Attribute::make('name')])
        ->list(RecordList::make()->filters([TextFilter::make('type')]))
        ->api();
    Panel::make('staff')->resources([$resource])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    expect($resource->find(3)->attributes)->toMatchArray(['id' => 3, 'type' => 'brief', '_private' => 'internal']);
    $this->get('/api/staff/projects/3')->assertExactJson(['data' => [
        'type' => 'projects', 'id' => '3', 'attributes' => ['name' => 'Elm'],
    ]]);
    $this->get('/api/staff/projects?filter[type]=brief&sort=type&fields[projects]=id,type')
        ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', '3')->assertSee('"attributes":{}', false);
});

it('rejects resource slugs that cannot be JSON:API types', function (): void {
    Panel::make('staff')->resources([Resource::make(ApiProject::class)->slug('_projects')->api()])->register();
})->throws(LogicException::class, 'Invalid JSON:API resource type');

it('adjusts or replaces the class API and keeps explicit opt-outs', function (): void {
    $resource = ApiProjectResource::make()->attributes([Attribute::make('name'), Attribute::make('status')]);
    $resource->lists(['active' => RecordList::make()]);
    Panel::make('first')->resources([$resource])->register();
    expect($resource->api(static function (Api $api): void {
        $api->record(false)->lists(['active']);
    }))->toBe($resource);
    Panel::make('second')->resources([$resource])->register();
    Panel::make('third')->resources([$resource->api(Api::make()->only([]))])->register();
    Panel::make('fourth')->resources([$resource->api(false)])->register();
    Panel::make('cleared')->resources([ApiProjectResource::make()->attributes(ApiProjectAttribute::class)->attributes(null)])->register();
    Panel::make('fifth')->resources([
        ApiProjectResource::make()
            ->list(null)
            ->lists(['active' => RecordList::make()])
            ->api(static fn (Api $api): Api => $api->defaultList()->lists(['active'])),
    ])->register();

    $this->get('/api/first/api-projects/1')->assertUnauthorized()->assertHeader('Content-Type', 'application/vnd.api+json');
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/first/api-projects/1')->assertExactJson(['data' => ['type' => 'api-projects', 'id' => '1', 'attributes' => ['name' => 'Oak']]]);
    $this->get('/api/first/api-projects')->assertNotFound();
    $this->get('/api/second/api-projects/1')->assertNotFound();
    $this->get('/api/second/api-projects')->assertNotFound();
    $this->get('/api/second/api-projects/lists/active')->assertJsonPath('data.0.attributes', ['name' => 'Oak']);
    $this->get('/api/third/api-projects')->assertOk()->assertSee('"attributes":{}', false);
    $this->get('/api/third/api-projects/lists/active')->assertNotFound();
    $this->get('/api/fourth/api-projects/1')->assertNotFound();
    $this->get('/api/cleared/api-projects/1')->assertNotFound();
    $this->get('/api/fifth/api-projects')->assertNotFound();
    $this->get('/api/fifth/api-projects/lists/active')->assertOk();
});

it('enforces panel admission and email verification without starting a session or redirecting', function (): void {
    config(['auth.providers.users.model' => ApiUser::class]);
    Panel::make('staff')
        ->login()
        ->canAccessPanel(static fn (ApiUser $user): bool => $user->staff)
        ->emailVerification()
        ->resources([ApiProjectResource::class])
        ->register();

    $path = '/api/staff/api-projects/3';
    $this->get($path)->assertUnauthorized()->assertHeaderMissing('Location');
    $user = new ApiUser;
    $user->staff = true;
    $this->actingAs($user)->get($path)->assertForbidden()->assertHeaderMissing('Location')->assertHeaderMissing('Set-Cookie');
    $user->email_verified_at = now();
    $this->get($path)->assertOk()->assertHeaderMissing('Set-Cookie');
    $user->staff = false;
    $this->get($path)->assertForbidden();
});

it('rejects malformed UUIDs before querying the database', function (): void {
    $model = new class extends Model
    {
        use HasUuids;

        protected $table = 'briefs';
    };
    Panel::make('staff')->resources([Resource::make($model::class)->slug('briefs')->attributes([])->api()])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/staff/briefs/invalid')->assertNotFound();
});

it('requires a user after custom API middleware and before shared membership middleware', function (string $resolver, array $shared): void {
    Panel::make('staff')
        ->apiMiddleware([$resolver])
        ->middleware([...$shared, VerifyMembership::class])
        ->resources([ApiProjectResource::class])
        ->register();

    $this->get('/api/staff/api-projects/1')->assertUnauthorized();
    $this->withToken('staff')->get('/api/staff/api-projects/1')->assertOk();
})->with([
    [ResolveApiUser::class, []],
    [AuthenticateApiUser::class, ['auth']],
]);

it('rejects a browser path that would route login to a record lookup', function (string $order): void {
    $api = Panel::make('staff')
        ->pages([])
        ->resources([Resource::make(ApiProject::class)->slug('projects')->attributes([])->api(Api::make()->defaultList(false))]);
    $browser = ($order === 'same' ? $api : Panel::make('office'))
        ->path('api/staff/projects')
        ->pages([])
        ->login()
        ->canAccessPanel(true);

    if ($order === 'browser first') {
        $browser->register();
    } elseif ($order === 'api first') {
        $api->register();
    }

    ($order === 'browser first' ? $api : $browser)->register();
})->with(['same', 'browser first', 'api first'])->throws(LogicException::class, 'overlaps');

it("checks browser paths against the tenant segment of a tenant panel's API", function (string $path, bool $overlaps): void {
    Panel::make('staff')->tenant(ApiProject::class)->pages([])
        ->resources([Resource::make(ApiProject::class)->slug('projects')->scopeToTenant(false)->attributes([])->api(Api::make()->defaultList(false))])
        ->register();
    $browser = Panel::make('office')->path($path)->pages([])->login()->canAccessPanel(true);

    $overlaps
        ? expect(static fn () => $browser->register())->toThrow(LogicException::class, 'overlaps a resource API route')
        : expect(static fn () => $browser->register())->not->toThrow(LogicException::class);
})->with([
    'without a tenant' => ['api/staff/projects', false],
    'under a tenant' => ['api/staff/acme/projects', true],
]);

it("rejects a tenant panel page that would share a tenant panel's API route", function (): void {
    Panel::make('staff')->tenant(ApiProject::class)->pages([])
        ->resources([Resource::make(ApiProject::class)->slug('projects')->scopeToTenant(false)->attributes([])->api(Api::make())])
        ->register();

    expect(static fn () => Panel::make('office')->path('api/staff')->tenant(ApiProject::class)->pages([Page::make('projects')])->register())
        ->toThrow(LogicException::class, 'overlaps a resource API route');
});

it('preserves text keys through cached routes', function (): void {
    DB::statement('create table briefs (code text primary key)');
    DB::table('briefs')->insert(['code' => '001']);
    $model = new class extends Model
    {
        protected $table = 'briefs';

        protected $primaryKey = 'code';

        protected $keyType = 'string';

        public $incrementing = false;
    };
    Panel::make('staff')->openApi()->resources([Resource::make($model::class)->slug('briefs')->attributes([])->api(Api::make()->only([]))])->register();
    $routes = Route::getRoutes();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }
    Route::setCompiledRoutes($routes->compile());

    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/staff/openapi.json')->assertOk()->assertSee('"properties":{}', false)
        ->assertJsonPath('paths./api/staff/briefs/{key}.get.operationId', 'staff.briefs.show');
    $this->get('/api/staff/briefs/001')->assertOk()->assertJsonPath('data.id', '001');
    $this->get('/api/staff/briefs/1')->assertNotFound();
});

it('distinguishes a policy status and callback failures from invalid selections', function (): void {
    $resource = Resource::make(ApiProject::class)->attributes([])->api()->authorizeResourceUsing(static fn () => Response::denyWithStatus(409, 'Unavailable.'));
    Panel::make('staff')->resources([$resource])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/staff/api-projects')->assertStatus(409)->assertJsonPath('errors.0.detail', 'Unavailable.');
    $resource->authorizeResourceUsing(static fn (): never => throw new InvalidArgumentException('Invalid sort.'));
    $this->get('/api/staff/api-projects')->assertServerError()->assertExactJson(['errors' => [[
        'status' => '500', 'title' => 'Internal Server Error',
    ]]]);
});

it('rejects invalid, duplicate or unknown named list routes', function (array $names): void {
    $resource = Resource::make(ApiProject::class)->lists(['active' => RecordList::make()])->api(Api::make()->lists($names));
    expect(static fn () => Panel::make('staff')->resources([$resource])->register())->toThrow(LogicException::class);
})->with([[['active', 'active']], [['{name}']], [['missing']]]);

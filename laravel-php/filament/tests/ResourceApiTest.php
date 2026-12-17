<?php

namespace Filament\Tests;

use Closure;
use Filament\Panel;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use LogicException;
use Opis\JsonSchema\Validator;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class ApiProject extends Model
{
    protected $table = 'projects';
}

class ApiUser extends User implements MustVerifyEmail {}

class ApiProjectResource extends Resource
{
    protected ?string $model = ApiProject::class;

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

function registerProjectApis(): void
{
    config(['auth.guards.api' => ['driver' => 'projects']]);
    Auth::viaRequest('projects', static fn (Request $request) => $request->bearerToken() === 'guest' ? null : new GenericUser([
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
            Filter::make('cost')->attribute('budget'),
            SelectFilter::make('status')->options(['open' => 'Open', 'closed' => 'Closed']),
        ]))
        ->lists([
            'summary' => RecordList::make(),
            'active' => RecordList::make()
                ->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))
                ->defaultSort('name')
                ->paginated([2, 5]),
        ]);

    $panel = static fn (string $id) => Panel::make($id)
        ->openApi()
        ->apiMiddleware(['auth:api'])
        ->middleware([VerifyMembership::class])
        ->canAccessPanel(static fn (GenericUser $user): bool => $user->role !== 'outsider')
        ->pages([]);
    $office = $panel('office')->resources([$resource->api()]);
    $staff = $panel('staff')->path('internal')->resources([
        $resource->api(static fn (Api $api) => $api->only(['name', 'status'])->lists(['active'])
            ->attributeSchema('status', JsonSchema::string()->enum(['open', 'closed']))),
        Resource::make(ApiProject::class)
            ->slug('directory')
            ->modifyQueryUsing(static fn (Builder $query, Request $request) => $query->where('organization_id', $request->attributes->get('organization')))
            ->table(Table::make()->columns([
                TextColumn::make('name'),
                TextColumn::make('budget')->sortable(),
            ])->defaultSort('budget')->paginated([2]))
            ->api(Api::make()->only(['name'])),
    ]);
    $resource->api(false);
    $office->register();
    $staff->register();

    expect($staff->getResource('projects'))->toBe($resource)->and($office->getResource('projects'))->toBe($resource);
}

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
            $parameters = array_column($operation['parameters'], 'schema', 'name');
            $schema = $operation['responses'][200]['content']['application/vnd.api+json']['schema'];
            $data = $schema['properties']['data'];
            $record = $data['items'] ?? $data;
            $type = $record['properties']['type']['const'];
            $fields = "fields[{$type}]";
            expect(array_keys($record['properties']['attributes']['properties']))->toBe($expected['fields'])
                ->and($parameters[$fields]['items']['enum'])->toBe($expected['fields']);

            if (! isset($expected['sizes'])) {
                expect(array_keys($parameters))->toEqualCanonicalizing(['key', $fields]);

                continue;
            }

            $names = [$fields, 'page[number]', 'page[size]'];

            foreach ($expected['filters'] ?? [] as $name => $options) {
                $names[] = "filter[{$name}]";
                expect($parameters["filter[{$name}]"]['enum'] ?? null)->toBe($options);
            }

            if (isset($expected['sort'])) {
                $names[] = 'sort';
            }

            expect(array_keys($parameters))->toEqualCanonicalizing($names)
                ->and($parameters['sort']['enum'] ?? null)->toBe($expected['sort'] ?? null)
                ->and($parameters['sort']['default'] ?? null)->toBe($expected['defaultSort'] ?? null)
                ->and($parameters['page[size]']['enum'])->toBe($expected['sizes'])
                ->and($parameters['page[size]']['default'])->toBe($expected['defaultSize']);
        }
    }

    expect(DB::getQueryLog())->toBeEmpty();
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

it('only advertises page sizes the HTTP API accepts', function (): void {
    $resource = Resource::make(ApiProject::class)->slug('projects')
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
        ->table(Table::make()->columns([
            TextColumn::make('name'), TextColumn::make('status'), TextColumn::make('active'), TextColumn::make('budget'),
        ])->filters([
            SelectFilter::make('enabled')->attribute('active')->options(static fn (GenericUser $user) => $user->id === 1 ? [0 => 'No', 1 => 'Yes'] : []),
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
        $response = $this->withToken($case['caller'] ?? 'manager')->get($case['path'], array_filter([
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

it('reserves `id` and `type` for resource identity without changing direct reads or list selections', function (): void {
    DB::statement('alter table projects add column type text');
    DB::statement('alter table projects add column _private text');
    DB::table('projects')->where('id', 3)->update(['type' => 'brief', '_private' => 'internal']);
    $resource = Resource::make(ApiProject::class)
        ->slug('projects')
        ->attributes([Attribute::make('id'), Attribute::make('type')->sortable(), Attribute::make('_private'), Attribute::make('name')])
        ->list(RecordList::make()->filters([Filter::make('type')]))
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
    Panel::make('fifth')->resources([
        ApiProjectResource::make()
            ->list(null)
            ->lists(['active' => RecordList::make()])
            ->api(static fn (Api $api) => $api->defaultList()->lists(['active'])),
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
    Panel::make('staff')->resources([Resource::make($model::class)->slug('briefs')->api()])->register();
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
        ->resources([Resource::make(ApiProject::class)->slug('projects')->api(Api::make()->defaultList(false))]);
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
    Panel::make('staff')->openApi()->resources([Resource::make($model::class)->slug('briefs')->api(Api::make()->only([]))])->register();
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
    $resource = Resource::make(ApiProject::class)->api()->authorizeResourceUsing(static fn () => Response::denyWithStatus(409, 'Unavailable.'));
    Panel::make('staff')->resources([$resource])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/staff/api-projects')->assertStatus(409)->assertJsonPath('errors.0.detail', 'Unavailable.');
    $resource->authorizeResourceUsing(static fn () => throw new InvalidArgumentException('Invalid sort.'));
    $this->get('/api/staff/api-projects')->assertServerError()->assertExactJson(['errors' => [[
        'status' => '500', 'title' => 'Internal Server Error',
    ]]]);
});

it('rejects invalid, duplicate or unknown named list routes', function (array $names): void {
    $resource = Resource::make(ApiProject::class)->lists(['active' => RecordList::make()])->api(Api::make()->lists($names));
    expect(static fn () => Panel::make('staff')->resources([$resource])->register())->toThrow(LogicException::class);
})->with([[['active', 'active']], [['{name}']], [['missing']]]);

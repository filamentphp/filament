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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use LogicException;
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

it('serves only the selected reads through the API guard and panel middleware', function (): void {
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
        ->apiMiddleware(['auth:api'])
        ->middleware([VerifyMembership::class])
        ->canAccessPanel(static fn (GenericUser $user): bool => $user->role !== 'outsider')
        ->pages([]);
    $office = $panel('office')->resources([$resource->api()]);
    $staff = $panel('staff')->path('internal')->resources([
        $resource->api(static fn (Api $api) => $api->only(['name', 'status'])->lists(['active'])),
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
    Panel::make('staff')->resources([Resource::make($model::class)->slug('briefs')->api()])->register();
    $routes = Route::getRoutes();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }
    Route::setCompiledRoutes($routes->compile());

    $this->actingAs(new GenericUser(['id' => 1]));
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

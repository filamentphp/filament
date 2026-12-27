<?php

namespace Filament\Tests\Panels\Livewire;

use Filament\Auth\Pages\Register;
use Filament\Facades\Filament;
use Filament\FilamentManager;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\IdentifyTenant;
use Filament\Http\Middleware\SetUpPanel;
use Filament\Panel;
use Filament\Tests\Fixtures\Models\DomainTeam;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Panels\Pages\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Component;
use Livewire\Drawer\Utils;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\Checksum;
use LogicException;

uses(TestCase::class);

beforeEach(function (): void {
    Livewire::component('panel-route-probe', PanelRouteProbe::class);

    Route::domain('app.example.test')
        ->middleware([
            'panel:tenant-menu-grouping',
            IdentifyTenant::class,
        ])
        ->get('/secure/{tenant}', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    PanelRouteProbe::$calls = 0;
    PanelRouteProbe::$tenantKeys = [];
    PanelRouteProbe::$configurationContexts = [];
});

function panelRouteSnapshot(TestCase $test, Team $tenant): array
{
    $response = $test
        ->get("https://app.example.test/secure/{$tenant->getRouteKey()}")
        ->assertSuccessful();

    return Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');
}

function updatePanelRoute(TestCase $test, array $snapshot, string $host, ?array $calls = null): TestResponse
{
    return $test
        ->withHeaders(['X-Livewire' => true])
        ->postJson("https://{$host}" . Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'updates' => [],
                'calls' => $calls ?? [['method' => 'record', 'params' => [], 'path' => '']],
            ]],
        ]);
}

/**
 * @param  array<array<string, mixed>>  $snapshots
 * @param  array<int, array<int, array<string, mixed>>>  $calls
 */
function updateBundledPanelRoutes(TestCase $test, array $snapshots, string $host = 'app.example.test', array $calls = []): TestResponse
{
    return $test
        ->withHeaders(['X-Livewire' => true])
        ->postJson("https://{$host}" . Livewire::getUpdateUri(), [
            'components' => array_map(static fn (array $snapshot, int $index): array => [
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'updates' => [],
                'calls' => $calls[$index] ?? [],
            ], $snapshots, array_keys($snapshots)),
        ]);
}

it('rejects replay of a panel snapshot on an unmatched host', function (): void {
    $snapshot = panelRouteSnapshot($this, Team::factory()->create());

    updatePanelRoute($this, $snapshot, 'other.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('stores opaque Filament context in snapshots', function (): void {
    $snapshot = panelRouteSnapshot($this, Team::factory()->create());
    $contexts = [
        $snapshot['memo']['filamentPanel'],
        $snapshot['memo']['filamentTenant'],
        $snapshot['memo']['filamentConfiguration'],
    ];

    foreach ($contexts as $context) {
        expect($context)->toMatch('/\A[a-f0-9]{64}\z/');
    }

    expect(implode('', $contexts))
        ->not->toContain('tenant-menu-grouping')
        ->not->toContain(Team::class);
});

it('recognizes panel routes using the setup middleware class', function (): void {
    Route::domain('direct.example.test')
        ->middleware([
            SetUpPanel::class . ':tenant-menu-grouping',
            Authenticate::class,
            IdentifyTenant::class,
        ])
        ->get('/direct/{tenant}', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $user = new RevocablePanelUser;
    $user->email = 'direct-panel@example.com';
    $user->name = 'Direct panel';
    $user->password = 'password';
    $user->save();

    $this->actingAs($user);

    RevocablePanelUser::$canAccessPanel = true;

    $tenant = Team::factory()->create();

    $response = $this
        ->get("https://direct.example.test/direct/{$tenant->getRouteKey()}")
        ->assertSuccessful();

    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    expect($snapshot['memo']['filamentPanel'])->toMatch('/\A[a-f0-9]{64}\z/');

    updatePanelRoute($this, $snapshot, 'direct.example.test')->assertSuccessful();

    auth()->logout();
    Livewire::flushState();

    updatePanelRoute($this, $snapshot, 'direct.example.test')->assertUnauthorized();
    updatePanelRoute($this, $snapshot, 'other.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(1);
});

it('allows the original panel route and restores its tenant on an update', function (): void {
    $tenant = Team::factory()->create();
    $snapshot = panelRouteSnapshot($this, $tenant);

    $response = updatePanelRoute($this, $snapshot, 'app.example.test')->assertSuccessful();

    expect(PanelRouteProbe::$calls)->toBe(1)
        ->and(PanelRouteProbe::$tenantKeys)->toBe([$tenant->getKey()]);

    $updatedSnapshot = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR);

    expect($updatedSnapshot['memo']['filamentPanel'])->toBe($snapshot['memo']['filamentPanel'])
        ->and($updatedSnapshot['memo']['filamentTenant'])->toBe($snapshot['memo']['filamentTenant']);
});

it('allows panel updates when HTTP requests run in a console runtime', function (string $panelId, string $host): void {
    Route::middleware("panel:{$panelId}")
        ->get('/console-runtime-probe', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $response = $this
        ->get("https://{$host}/console-runtime-probe")
        ->assertSuccessful();

    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    expect(app()->runningInConsole())->toBeTrue();

    $this->withSession(['_token' => 'console-runtime-token'])
        ->withHeader('X-CSRF-TOKEN', 'console-runtime-token');

    $environment = app('env');
    app()->instance('env', 'local');

    try {
        updatePanelRoute($this, $snapshot, $host)->assertSuccessful();
        updatePanelRoute($this, $snapshot, 'other.example.test')->assertNotFound();

        foreach (["http://{$host}", "https://{$host}:8443"] as $origin) {
            $this->postJson($origin . Livewire::getUpdateUri(), [
                'components' => [[
                    'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    'updates' => [],
                    'calls' => [['method' => 'record', 'params' => [], 'path' => '']],
                ]],
            ])->assertNotFound();
        }

        expect(PanelRouteProbe::$calls)->toBe(1);
    } finally {
        app()->instance('env', $environment);
    }
})->with([
    'no configured domains' => ['admin', 'app.example.test'],
    'single domain' => ['single-domain', 'example3.com'],
    'first domain' => ['multi-domain', 'example.com'],
    'second domain' => ['multi-domain', 'example2.com'],
]);

it('does not recover from custom domain resolution failures in console runtimes', function (): void {
    app()->instance('filament', app(RejectingDomainFilamentManager::class));
    Filament::clearResolvedInstance('filament');

    Route::middleware('panel:admin')
        ->get('/rejected-domain-probe', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $response = $this->get('https://app.example.test/rejected-domain-probe')->assertSuccessful();
    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    $this->withSession(['_token' => 'console-runtime-token'])
        ->withHeader('X-CSRF-TOKEN', 'console-runtime-token')
        ->withoutExceptionHandling();

    $environment = app('env');
    app()->instance('env', 'local');

    try {
        expect(fn () => updatePanelRoute($this, $snapshot, 'app.example.test'))
            ->toThrow(LogicException::class, 'Application domain rejected.');

        expect(PanelRouteProbe::$calls)->toBe(0);
    } finally {
        app()->instance('env', $environment);
    }
});

it('rejects replay when an unprotected route matches on another host', function (): void {
    Route::domain('other.example.test')
        ->get('/secure/{tenant}', fn (): string => 'Unprotected route');

    $snapshot = panelRouteSnapshot($this, Team::factory()->create());

    updatePanelRoute($this, $snapshot, 'other.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects replay on another host even when the same panel route pattern matches', function (): void {
    Route::domain('{subdomain}.example.test')
        ->middleware([
            'panel:tenant-menu-grouping',
            IdentifyTenant::class,
        ])
        ->get('/shared/{tenant}', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $tenant = Team::factory()->create();

    $response = $this
        ->get("https://one.example.test/shared/{$tenant->getRouteKey()}")
        ->assertSuccessful();

    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    updatePanelRoute($this, $snapshot, 'two.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects replay when tenant access is revoked', function (): void {
    $user = new RevocableTenantUser;
    $user->email = 'revocable@example.com';
    $user->name = 'Revocable';
    $user->password = 'password';
    $user->save();

    $this->actingAs($user);

    RevocableTenantUser::$canAccessTenant = true;

    $snapshot = panelRouteSnapshot($this, Team::factory()->create());

    RevocableTenantUser::$canAccessTenant = false;

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rechecks panel authorization before an update action', function (): void {
    Route::domain('admin.example.test')
        ->middleware([
            'panel:admin',
            Authenticate::class,
        ])
        ->get('/protected', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $user = new RevocablePanelUser;
    $user->email = 'revocable-panel@example.com';
    $user->name = 'Revocable panel';
    $user->password = 'password';
    $user->save();

    $this->actingAs($user);

    RevocablePanelUser::$canAccessPanel = true;

    $response = $this
        ->get('https://admin.example.test/protected')
        ->assertSuccessful();

    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    RevocablePanelUser::$canAccessPanel = false;

    updatePanelRoute($this, $snapshot, 'admin.example.test')->assertForbidden();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('binds the registration page of a domain-bound panel to its original host', function (): void {
    auth()->logout();

    Route::domain('registration.example.test')
        ->middleware(Filament::getPanel('single-domain')->getMiddleware())
        ->get('/domain-bound-registration', Register::class);

    $response = $this
        ->get('https://registration.example.test/domain-bound-registration')
        ->assertSuccessful();

    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    expect($snapshot['memo']['origin'])->toBe('https://registration.example.test');

    updatePanelRoute($this, $snapshot, 'registration.example.test', [])->assertSuccessful();
    updatePanelRoute($this, $snapshot, 'other.example.test', [])->assertNotFound();
});

it('binds a `tenantDomain()` page to its tenant host', function (): void {
    $tenant = DomainTeam::factory()->create(['domain' => 'acme.example.test']);

    Filament::getPanel('domain-tenancy')->resolveTenantUsing(
        static fn (string $key): DomainTeam => DomainTeam::query()->where('domain', $key)->firstOrFail(),
    );

    $user = new RevocablePanelUser;
    $user->email = 'domain-tenant@example.com';
    $user->name = 'Domain tenant';
    $user->password = 'password';
    $user->email_verified_at = now();
    $user->save();

    $this->actingAs($user);

    RevocablePanelUser::$canAccessPanel = true;

    $response = $this
        ->get("https://{$tenant->domain}/domain-tenancy")
        ->assertSuccessful();

    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    expect($snapshot['memo']['origin'])->toBe("https://{$tenant->domain}");

    updatePanelRoute($this, $snapshot, $tenant->domain, [])->assertSuccessful();
    updatePanelRoute($this, $snapshot, 'example.test', [])->assertNotFound();
});

it('preserves the panel context for newly mounted children', function (bool $isLazy, bool $isDeferred): void {
    $tenant = Team::factory()->create();
    $snapshot = panelRouteSnapshot($this, $tenant);

    $response = updatePanelRoute($this, $snapshot, 'app.example.test', [
        ['method' => 'showChild', 'params' => [$isLazy, $isDeferred]],
    ])->assertSuccessful();

    $html = $response->json('components.0.effects.html');
    $childSnapshot = Utils::extractAttributeDataFromHtml($html, 'wire:snapshot');

    if ($isLazy || $isDeferred) {
        preg_match("/__lazyLoad\\('([^']+)'\\)/", html_entity_decode($html), $matches);

        expect($matches[1] ?? null)->not->toBeNull();

        // A fresh update request does not retain components registered while rendering the placeholder.
        app()->forgetInstance('livewire.finder');
        app()->forgetInstance('livewire.factory');
        Livewire::component('panel-route-probe', PanelRouteProbe::class);

        $response = updatePanelRoute($this, $childSnapshot, 'app.example.test', [
            ['method' => '__lazyLoad', 'params' => [$matches[1]]],
        ])->assertSuccessful();

        $childSnapshot = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR);
    }

    updatePanelRoute($this, $childSnapshot, 'app.example.test')->assertSuccessful();
    updatePanelRoute($this, $childSnapshot, 'other.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(1)
        ->and(PanelRouteProbe::$tenantKeys)->toBe([$tenant->getKey()]);
})->with([
    'eager' => [false, false],
    'lazy' => [true, false],
    'deferred' => [false, true],
]);

it('allows a cold lazy update bundled with an ordinary action across routes in the same tenant', function (bool $isLazyFirst, string $loadingAttribute): void {
    Route::domain('app.example.test')
        ->middleware([
            'panel:tenant-menu-grouping',
            IdentifyTenant::class,
        ])
        ->get('/bundled-lazy/{tenant}', fn (): string => Blade::render("<livewire:panel-route-probe {$loadingAttribute} />"));

    $tenant = Team::factory()->create();
    $ordinarySnapshot = panelRouteSnapshot($this, $tenant);
    $response = $this->get("https://app.example.test/bundled-lazy/{$tenant->getRouteKey()}")->assertSuccessful();
    $html = $response->getContent();
    $lazySnapshot = Utils::extractAttributeDataFromHtml($html, 'wire:snapshot');

    preg_match("/__lazyLoad\\('([^']+)'\\)/", html_entity_decode($html), $matches);

    expect($matches[1] ?? null)->not->toBeNull();

    // Start with the component registrations that a fresh update request would have.
    app()->forgetInstance('livewire.finder');
    app()->forgetInstance('livewire.factory');
    Livewire::component('panel-route-probe', PanelRouteProbe::class);

    $snapshots = [$lazySnapshot, $ordinarySnapshot];
    $calls = [
        [['method' => '__lazyLoad', 'params' => [$matches[1]], 'path' => '']],
        [['method' => 'record', 'params' => [], 'path' => '']],
    ];

    if (! $isLazyFirst) {
        $snapshots = array_reverse($snapshots);
        $calls = array_reverse($calls);
    }

    $response = updateBundledPanelRoutes($this, $snapshots, calls: $calls)->assertSuccessful();
    $lazyIndex = $isLazyFirst ? 0 : 1;
    $mountedSnapshot = json_decode($response->json("components.{$lazyIndex}.snapshot"), true, flags: JSON_THROW_ON_ERROR);

    updatePanelRoute($this, $mountedSnapshot, 'app.example.test')->assertSuccessful();

    expect(PanelRouteProbe::$calls)->toBe(2)
        ->and(PanelRouteProbe::$tenantKeys)->toBe([$tenant->getKey(), $tenant->getKey()]);
})->with(['lazy first' => true, 'ordinary first' => false])
    ->with(['lazy', 'defer']);

it('rejects lazy mount parameters from a different panel context', function (bool $isPanelOuter, string $loadingAttribute): void {
    Route::domain('app.example.test')
        ->middleware('panel:tenant-menu-grouping')
        ->get('/panel-lazy-probe', fn (): string => Blade::render("<livewire:panel-route-probe {$loadingAttribute} />"));

    Route::get('/public-lazy-probe', fn (): string => Blade::render("<livewire:panel-route-probe {$loadingAttribute} />"));

    $snapshots = [];
    $mountParameters = [];

    foreach (['panel', 'public'] as $context) {
        $response = $this->get("https://app.example.test/{$context}-lazy-probe")->assertSuccessful();
        $html = $response->getContent();
        $snapshots[$context] = Utils::extractAttributeDataFromHtml($html, 'wire:snapshot');

        preg_match("/__lazyLoad\\('([^']+)'\\)/", html_entity_decode($html), $matches);

        expect($matches[1] ?? null)->not->toBeNull();

        $mountParameters[$context] = $matches[1];
    }

    updatePanelRoute($this, $snapshots[$isPanelOuter ? 'panel' : 'public'], 'app.example.test', [
        ['method' => 'record', 'params' => []],
        ['method' => '__lazyLoad', 'params' => [$mountParameters[$isPanelOuter ? 'public' : 'panel']]],
    ])->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
})->with(['panel component' => true, 'public component' => false])
    ->with(['lazy', 'defer']);

it('rejects lazy mount parameters from a different tenant', function (): void {
    Route::domain('app.example.test')
        ->middleware([
            'panel:tenant-menu-grouping',
            IdentifyTenant::class,
        ])
        ->get('/tenant-lazy-probe/{tenant}', fn (): string => Blade::render('<livewire:panel-route-probe lazy />'));

    $snapshots = [];
    $mountParameters = [];

    foreach ([Team::factory()->create(), Team::factory()->create()] as $tenant) {
        $response = $this
            ->get("https://app.example.test/tenant-lazy-probe/{$tenant->getRouteKey()}")
            ->assertSuccessful();
        $html = $response->getContent();
        $snapshots[] = Utils::extractAttributeDataFromHtml($html, 'wire:snapshot');

        preg_match("/__lazyLoad\\('([^']+)'\\)/", html_entity_decode($html), $matches);

        expect($matches[1] ?? null)->not->toBeNull();

        $mountParameters[] = $matches[1];
    }

    updatePanelRoute($this, $snapshots[0], 'app.example.test', [
        ['method' => 'record', 'params' => []],
        ['method' => '__lazyLoad', 'params' => [$mountParameters[1]]],
    ])->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects lazy mount parameters from a different origin', function (): void {
    foreach (['app.example.test', 'other.example.test'] as $host) {
        Route::domain($host)
            ->middleware([
                'panel:tenant-menu-grouping',
                IdentifyTenant::class,
            ])
            ->get('/origin-lazy-probe/{tenant}', fn (): string => Blade::render('<livewire:panel-route-probe lazy />'));
    }

    $tenant = Team::factory()->create();
    $snapshots = [];
    $mountParameters = [];

    foreach (['app.example.test', 'other.example.test'] as $host) {
        $response = $this
            ->get("https://{$host}/origin-lazy-probe/{$tenant->getRouteKey()}")
            ->assertSuccessful();
        $html = $response->getContent();
        $snapshots[$host] = Utils::extractAttributeDataFromHtml($html, 'wire:snapshot');

        preg_match("/__lazyLoad\\('([^']+)'\\)/", html_entity_decode($html), $matches);

        expect($matches[1] ?? null)->not->toBeNull();

        $mountParameters[$host] = $matches[1];
    }

    // Livewire binds lazy mount parameters to the placeholder that rendered them, so another origin's parameters are rejected before persistent middleware can check their origin.
    updatePanelRoute($this, $snapshots['app.example.test'], 'app.example.test', [
        ['method' => '__lazyLoad', 'params' => [$mountParameters['other.example.test']]],
    ])->assertStatus(419);

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects bundled panel and non-panel updates', function (bool $isPanelFirst): void {
    $panelSnapshot = panelRouteSnapshot($this, Team::factory()->create());

    Route::get('/public-probe', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $response = $this
        ->get('https://app.example.test/public-probe')
        ->assertSuccessful();

    $publicSnapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');
    $snapshots = $isPanelFirst ? [$panelSnapshot, $publicSnapshot] : [$publicSnapshot, $panelSnapshot];

    updateBundledPanelRoutes($this, $snapshots, calls: [[
        ['method' => 'record', 'params' => [], 'path' => ''],
    ]])->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
})->with(['panel first' => true, 'non-panel first' => false]);

it('rejects bundled updates from different panels', function (bool $isTenantPanelFirst): void {
    Route::domain('app.example.test')
        ->middleware('panel:admin')
        ->get('/admin-probe', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $tenantPanelSnapshot = panelRouteSnapshot($this, Team::factory()->create());
    $adminPanelResponse = $this
        ->get('https://app.example.test/admin-probe')
        ->assertSuccessful();
    $adminPanelSnapshot = Utils::extractAttributeDataFromHtml($adminPanelResponse->getContent(), 'wire:snapshot');
    $snapshots = $isTenantPanelFirst ?
        [$tenantPanelSnapshot, $adminPanelSnapshot] :
        [$adminPanelSnapshot, $tenantPanelSnapshot];

    updateBundledPanelRoutes($this, $snapshots)->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
})->with(['tenant panel first' => true, 'admin panel first' => false]);

it('rejects bundled updates from different tenants', function (): void {
    $firstSnapshot = panelRouteSnapshot($this, Team::factory()->create());
    $secondSnapshot = panelRouteSnapshot($this, Team::factory()->create());

    updateBundledPanelRoutes($this, [$firstSnapshot, $secondSnapshot])->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects bundled updates from different origins', function (bool $isCurrentOriginFirst): void {
    Route::domain('other.example.test')
        ->middleware([
            'panel:tenant-menu-grouping',
            IdentifyTenant::class,
        ])
        ->get('/other-secure/{tenant}', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $tenant = Team::factory()->create();
    $currentOriginSnapshot = panelRouteSnapshot($this, $tenant);
    $otherOriginResponse = $this
        ->get("https://other.example.test/other-secure/{$tenant->getRouteKey()}")
        ->assertSuccessful();
    $otherOriginSnapshot = Utils::extractAttributeDataFromHtml($otherOriginResponse->getContent(), 'wire:snapshot');
    $snapshots = $isCurrentOriginFirst
        ? [$currentOriginSnapshot, $otherOriginSnapshot]
        : [$otherOriginSnapshot, $currentOriginSnapshot];

    updateBundledPanelRoutes($this, $snapshots)->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
})->with(['current origin first' => true, 'other origin first' => false]);

it('rejects a stale route in a bundle', function (): void {
    Route::domain('app.example.test')
        ->middleware([
            'panel:tenant-menu-grouping',
            IdentifyTenant::class,
        ])
        ->get('/removed-bundle/{tenant}', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $tenant = Team::factory()->create();
    $validSnapshot = panelRouteSnapshot($this, $tenant);
    $staleResponse = $this
        ->get("https://app.example.test/removed-bundle/{$tenant->getRouteKey()}")
        ->assertSuccessful();
    $staleSnapshot = Utils::extractAttributeDataFromHtml($staleResponse->getContent(), 'wire:snapshot');
    $remainingRoutes = new RouteCollection;

    foreach (Route::getRoutes() as $route) {
        if ($route->uri() === 'removed-bundle/{tenant}') {
            continue;
        }

        $remainingRoutes->add($route);
    }

    Route::setRoutes($remainingRoutes);

    updateBundledPanelRoutes($this, [$validSnapshot, $staleSnapshot])->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects an update when a tenant route key resolves to a different tenant', function (): void {
    $user = User::factory()->create();
    $originalTenant = Team::factory()->create(['slug' => 'reassigned-tenant']);

    $this->actingAs($user);

    Route::domain('app.example.test')
        ->middleware([
            'panel:slug-tenancy',
            IdentifyTenant::class,
        ])
        ->get('/tenant-route-key/{tenant}', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $response = $this
        ->get('https://app.example.test/tenant-route-key/reassigned-tenant')
        ->assertSuccessful();
    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    $originalTenant->update(['slug' => 'original-tenant-moved']);
    Team::factory()->create(['slug' => 'reassigned-tenant']);

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects an update when a custom resolver returns a different tenant on another host', function (): void {
    $user = User::factory()->create();
    $firstTenant = Team::factory()->create();
    $secondTenant = Team::factory()->create();

    $this->actingAs($user);

    Filament::getPanel('slug-tenancy')->resolveTenantUsing(
        static fn (string $key): Team => request()->getHost() === 'app.example.test' ? $firstTenant : $secondTenant,
    );

    Route::middleware([
        'panel:slug-tenancy',
        IdentifyTenant::class,
    ])->get('/host-resolved-tenant/{tenant}', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $response = $this
        ->get('https://app.example.test/host-resolved-tenant/shared')
        ->assertSuccessful();
    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    expect($snapshot['memo']['origin'])->toBe('https://app.example.test');

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertSuccessful();
    updatePanelRoute($this, $snapshot, 'other.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(1)
        ->and(PanelRouteProbe::$tenantKeys)->toBe([$firstTenant->getKey()]);
});

it('rejects an update when middleware restores a different panel', function (): void {
    Route::domain('app.example.test')
        ->middleware('panel:admin')
        ->get('/restored-panel-probe', fn (): string => Blade::render('<livewire:panel-route-probe />'))
        ->name('restored-panel-probe');

    $response = $this
        ->get('https://app.example.test/restored-panel-probe')
        ->assertSuccessful();
    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');
    $replacementRoute = Route::domain('app.example.test')
        ->middleware(['panel:admin', 'panel:tenancy'])
        ->get('/restored-panel-probe', fn (): string => Blade::render('<livewire:panel-route-probe />'))
        ->name('restored-panel-probe');
    $remainingRoutes = new RouteCollection;

    foreach (Route::getRoutes() as $route) {
        if ($route->uri() === 'restored-panel-probe') {
            continue;
        }

        $remainingRoutes->add($route);
    }

    $remainingRoutes->add($replacementRoute);
    Route::setRoutes($remainingRoutes);

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects an update when middleware restores a different configuration', function (string $middleware): void {
    Route::domain('app.example.test')
        ->middleware(['panel:admin', "{$middleware}:first"])
        ->get('/restored-configuration-probe', fn (): string => Blade::render('<livewire:panel-route-probe />'))
        ->name('restored-configuration-probe');

    $response = $this
        ->get('https://app.example.test/restored-configuration-probe')
        ->assertSuccessful();
    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    expect($snapshot['memo']['filamentConfiguration'])->toMatch('/\A[a-f0-9]{64}\z/');

    $replacementRoute = Route::domain('app.example.test')
        ->middleware(['panel:admin', "{$middleware}:second"])
        ->get('/restored-configuration-probe', fn (): string => Blade::render('<livewire:panel-route-probe />'))
        ->name('restored-configuration-probe');
    $remainingRoutes = new RouteCollection;

    foreach (Route::getRoutes() as $route) {
        if ($route->uri() === 'restored-configuration-probe') {
            continue;
        }

        $remainingRoutes->add($route);
    }

    $remainingRoutes->add($replacementRoute);
    Route::setRoutes($remainingRoutes);

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
})->with([
    'page configuration' => ['page-configuration'],
    'resource configuration' => ['resource-configuration'],
]);

it('allows bundled updates from the same panel and tenant across routes', function (): void {
    Route::domain('app.example.test')
        ->middleware([
            'panel:tenant-menu-grouping',
            IdentifyTenant::class,
        ])
        ->get('/same-context/{tenant}', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $tenant = Team::factory()->create();
    $firstSnapshot = panelRouteSnapshot($this, $tenant);
    $secondResponse = $this
        ->get("https://app.example.test/same-context/{$tenant->getRouteKey()}")
        ->assertSuccessful();
    $secondSnapshot = Utils::extractAttributeDataFromHtml($secondResponse->getContent(), 'wire:snapshot');

    updateBundledPanelRoutes($this, [$firstSnapshot, $secondSnapshot])->assertSuccessful();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('allows bundled updates from different configurations in the same panel', function (): void {
    Route::domain('app.example.test')
        ->middleware(['panel:admin', 'page-configuration:first'])
        ->get('/first-configuration-probe', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    Route::domain('app.example.test')
        ->middleware(['panel:admin', 'page-configuration:second'])
        ->get('/second-configuration-probe', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $snapshots = [];

    foreach (['first', 'second'] as $configuration) {
        $response = $this
            ->get("https://app.example.test/{$configuration}-configuration-probe")
            ->assertSuccessful();
        $snapshots[] = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');
    }

    updateBundledPanelRoutes($this, $snapshots, calls: [
        [['method' => 'record', 'params' => [], 'path' => '']],
        [['method' => 'record', 'params' => [], 'path' => '']],
    ])->assertSuccessful();

    expect(PanelRouteProbe::$calls)->toBe(2)
        ->and(PanelRouteProbe::$configurationContexts)->toBe([
            ['page' => 'first', 'resource' => null],
            ['page' => 'second', 'resource' => null],
        ]);
});

it('allows path-only panel updates on the original host', function (): void {
    Route::middleware([
        'panel:tenant-menu-grouping',
        IdentifyTenant::class,
    ])->get('/path-only/{tenant}', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $tenant = Team::factory()->create();

    $response = $this
        ->get("https://app.example.test/path-only/{$tenant->getRouteKey()}")
        ->assertSuccessful();

    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    expect($snapshot['memo']['filamentPanel'])->toMatch('/\A[a-f0-9]{64}\z/');

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertSuccessful();

    expect(PanelRouteProbe::$tenantKeys)->toBe([$tenant->getKey()]);
});

it('rejects a path-only panel update when another host resolves the same path to a public route', function (): void {
    Route::domain('other.example.test')
        ->get('/path-only-collision/{tenant}', fn (): string => 'Public route');

    Route::middleware([
        'panel:tenant-menu-grouping',
        IdentifyTenant::class,
    ])->get('/path-only-collision/{tenant}', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $tenant = Team::factory()->create();

    $response = $this
        ->get("https://app.example.test/path-only-collision/{$tenant->getRouteKey()}")
        ->assertSuccessful();

    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    expect($snapshot['memo']['origin'])->toBe('https://app.example.test');

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertSuccessful();
    updatePanelRoute($this, $snapshot, 'other.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(1);
});

it('rejects a path-only panel update when its route no longer matches', function (): void {
    Route::middleware('panel:tenant-menu-grouping')
        ->get('/path-only-removed', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $response = $this
        ->get('https://app.example.test/path-only-removed')
        ->assertSuccessful();

    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');
    $remainingRoutes = new RouteCollection;

    foreach (Route::getRoutes() as $route) {
        if ($route->uri() === 'path-only-removed') {
            continue;
        }

        $remainingRoutes->add($route);
    }

    Route::setRoutes($remainingRoutes);

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects a path-only panel update when only a panel fallback route matches', function (): void {
    Route::middleware('panel:tenant-menu-grouping')
        ->get('/path-only-fallback', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $response = $this
        ->get('https://app.example.test/path-only-fallback')
        ->assertSuccessful();

    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    Route::fallback(fn (): string => 'Fallback')
        ->middleware('panel:tenant-menu-grouping');

    $remainingRoutes = new RouteCollection;

    foreach (Route::getRoutes() as $route) {
        if ($route->uri() === 'path-only-fallback') {
            continue;
        }

        $remainingRoutes->add($route);
    }

    Route::setRoutes($remainingRoutes);

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects a signed snapshot without Livewire origin context', function (): void {
    $snapshot = panelRouteSnapshot($this, Team::factory()->create());

    unset($snapshot['memo']['origin'], $snapshot['checksum']);

    $snapshot['checksum'] = Checksum::generate($snapshot);

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects a signed snapshot without Livewire route context', function (): void {
    $snapshot = panelRouteSnapshot($this, Team::factory()->create());

    unset($snapshot['memo']['route'], $snapshot['checksum']);

    $snapshot['checksum'] = Checksum::generate($snapshot);

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects an unauthenticated update containing only a snapshot checksum', function (): void {
    auth()->logout();

    updatePanelRoute($this, ['checksum' => 'x'], 'app.example.test', [])->assertNotFound();
});

it('rejects malformed snapshots before checksum verification', function (string $key, mixed $value, bool $isLazy): void {
    $snapshot = panelRouteSnapshot($this, Team::factory()->create());
    $malformedSnapshot = $snapshot;

    data_forget($malformedSnapshot, $key);

    if ($value !== null) {
        data_set($malformedSnapshot, $key, $value);
    }

    auth()->logout();

    if ($isLazy) {
        updatePanelRoute($this, $snapshot, 'app.example.test', [
            ['method' => '__lazyLoad', 'params' => [base64_encode(json_encode($malformedSnapshot, JSON_THROW_ON_ERROR))]],
        ])->assertNotFound();
    } else {
        updatePanelRoute($this, $malformedSnapshot, 'app.example.test')->assertNotFound();
    }

    expect(PanelRouteProbe::$calls)->toBe(0);
})->with([
    'missing data' => ['data', null],
    'invalid data' => ['data', 'invalid'],
    'missing memo' => ['memo', null],
    'invalid memo' => ['memo', 'invalid'],
    'missing component ID' => ['memo.id', null],
    'invalid component ID' => ['memo.id', ['invalid']],
    'missing component name' => ['memo.name', null],
    'invalid component name' => ['memo.name', ['invalid']],
    'integer component name' => ['memo.name', 123],
    'boolean component name' => ['memo.name', true],
    'float component name' => ['memo.name', 1.5],
])->with(['ordinary snapshot' => false, 'lazy mount snapshot' => true]);

it('rejects a signed panel snapshot from before panel context was added', function (): void {
    $snapshot = panelRouteSnapshot($this, Team::factory()->create());

    unset($snapshot['memo']['filamentPanel'], $snapshot['checksum']);

    $snapshot['checksum'] = Checksum::generate($snapshot);

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects a signed panel snapshot from before tenant context was added', function (): void {
    $snapshot = panelRouteSnapshot($this, Team::factory()->create());

    unset($snapshot['memo']['filamentTenant'], $snapshot['checksum']);

    $snapshot['checksum'] = Checksum::generate($snapshot);

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('rejects a signed panel snapshot from before configuration context was added', function (): void {
    $snapshot = panelRouteSnapshot($this, Team::factory()->create());

    unset($snapshot['memo']['filamentConfiguration'], $snapshot['checksum']);

    $snapshot['checksum'] = Checksum::generate($snapshot);

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertNotFound();

    expect(PanelRouteProbe::$calls)->toBe(0);
});

it('allows non-panel Livewire updates on the original host', function (): void {
    Route::get('/public-probe', fn (): string => Blade::render('<livewire:panel-route-probe />'));

    $response = $this
        ->get('https://app.example.test/public-probe')
        ->assertSuccessful();

    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');

    expect($snapshot['memo']['filamentPanel'])->toBeFalse()
        ->and($snapshot['memo']['filamentTenant'])->toBeFalse()
        ->and($snapshot['memo']['filamentConfiguration'])->toBeFalse();

    updatePanelRoute($this, $snapshot, 'app.example.test')->assertSuccessful();

    expect(PanelRouteProbe::$calls)->toBe(1);
});

class RejectingDomainFilamentManager extends FilamentManager
{
    public function getCurrentDomain(?string $testingDomain = null): string
    {
        throw new LogicException('Application domain rejected.');
    }
}

class PanelRouteProbe extends Component
{
    public static int $calls = 0;

    /** @var array<int | string> */
    public static array $tenantKeys = [];

    /** @var array<int, array{page: ?string, resource: ?string}> */
    public static array $configurationContexts = [];

    public bool $shouldShowChild = false;

    public bool $isChildLazy = false;

    public bool $isChildDeferred = false;

    public function showChild(bool $isLazy, bool $isDeferred): void
    {
        $this->shouldShowChild = true;
        $this->isChildLazy = $isLazy;
        $this->isChildDeferred = $isDeferred;
    }

    public function record(): void
    {
        static::$calls++;
        static::$tenantKeys[] = Filament::getTenant()?->getKey();
        static::$configurationContexts[] = [
            'page' => Filament::getCurrentPageConfigurationKey(),
            'resource' => Filament::getCurrentResourceConfigurationKey(),
        ];
    }

    public function render(): string
    {
        return '<div>@if ($shouldShowChild)<livewire:panel-route-probe :lazy="$isChildLazy" :defer="$isChildDeferred" />@endif</div>';
    }
}

class RevocableTenantUser extends User
{
    protected $table = 'users';

    public static bool $canAccessTenant = true;

    public function canAccessTenant(Model $tenant): bool
    {
        return static::$canAccessTenant;
    }
}

class RevocablePanelUser extends User
{
    protected $table = 'users';

    public static bool $canAccessPanel = true;

    public function canAccessPanel(Panel $panel): bool
    {
        return static::$canAccessPanel;
    }
}

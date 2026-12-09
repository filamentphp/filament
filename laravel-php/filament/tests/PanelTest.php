<?php

use Filament\Laravel\Binding;
use Filament\Laravel\Context;
use Filament\Laravel\Forms\Form;
use Filament\Laravel\Forms\TextInput;
use Filament\Laravel\Page;
use Filament\Laravel\Panel;
use Filament\Laravel\Schema\Text;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

it('registers the default dashboard and panel redirect', function (): void {
    Panel::make('admin')->register();

    $this->get('/admin')->assertRedirect('/admin/dashboard')->assertHeader('Location', '/admin/dashboard');
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('component', 'filament/Page')
        ->assertJsonPath('props.panel', [
            'id' => 'admin',
            'path' => '/admin',
            'brandName' => 'admin',
            'navigation' => [['label' => 'Dashboard', 'url' => '/admin/dashboard', 'active' => true]],
        ])
        ->assertJsonPath('props.page', [
            'title' => 'Dashboard',
            'methodsUrl' => '/admin/dashboard',
            'schema' => [],
        ]);

    expect(route('filament.admin.pages.dashboard', absolute: false))->toBe('/admin/dashboard');
    expect(route('filament.admin.pages.dashboard.methods', absolute: false))->toBe('/admin/dashboard');
});

it('keeps page query inputs in the advertised method URL for record resolution through cached routes', function (): void {
    Panel::make('admin')->path('staff')->pages([Page::make('edit')->schema([
        Form::make('form')
            ->binding(Binding::model(RoutedRecord::class)->recordUsing(static fn (Request $request): RoutedRecord => new RoutedRecord($request->query('record'))))
            ->schema([
                TextInput::make('title'),
                Text::make(static fn (RoutedRecord $record): string => $record->id),
            ]),
    ])])->register();

    $routes = Route::getRoutes();
    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }
    Route::setCompiledRoutes($routes->compile());

    $response = $this->get('/staff/edit?record=project%2F42&filters%5B%5D=open&filters%5B%5D=mine', ['X-Inertia' => 'true'])
        ->assertOk()->assertJsonPath('props.page.schema.0.schema.1.props.content', 'project/42');
    $methodsUrl = $response->json('props.page.methodsUrl');
    expect(parse_url($methodsUrl, PHP_URL_PATH))->toBe('/staff/edit');
    parse_str(parse_url($methodsUrl, PHP_URL_QUERY), $query);
    expect($query)->toBe(['filters' => ['open', 'mine'], 'record' => 'project/42']);

    $this->postJson($methodsUrl, [
        'component' => 'form', 'method' => 'submit', 'state' => ['title' => 'Changed', 'record' => 'forged'],
        'arguments' => ['record' => 'forged'],
    ])->assertOk()->assertJsonPath('submitted.schema.1.props.content', 'project/42');
    $this->postJson('/staff/edit/methods', ['component' => 'form', 'method' => 'submit'])->assertNotFound();
    $this->putJson('/staff/edit')->assertStatus(405);
});

it('rejects Inertia method visits and non-JSON bodies without changing the GET route', function (): void {
    Panel::make('admin')->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertHeader('X-Inertia', 'true');
    $this->postJson('/admin/dashboard', [], ['X-Inertia' => 'true'])->assertBadRequest()
        ->assertJsonPath('message', 'Component methods must be called with JSON, not an Inertia visit.');
    $this->post('/admin/dashboard', [], ['Accept' => 'application/json', 'X-Inertia' => 'true'])->assertStatus(415)
        ->assertJsonPath('message', 'The request body must be JSON.');
});

it('returns JSON authentication failures for method requests through native auth middleware', function (): void {
    Panel::make('app')->middleware(['auth'])->register();

    $this->postJson('/app/dashboard', ['component' => 'form', 'method' => 'submit'])
        ->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
});

it('keeps panel paths, branding and ordered page navigation independent', function (): void {
    Panel::make('admin')
        ->path('staff/')
        ->brandName('Acme Admin')
        ->pages([Page::make('reports')->title('Reports'), Page::make('settings')->title('Settings')])
        ->register();

    Panel::make('app')->path('/')->register();
    Panel::make('empty')->pages([])->register();

    $this->get('/staff')->assertRedirect('/staff/reports');
    $this->get('/')->assertRedirect('/dashboard');
    $this->get('/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.panel.id', 'app');
    $this->get('/empty')->assertNotFound();
    $this->get('/staff/settings', ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.panel.brandName', 'Acme Admin')
        ->assertJsonPath('props.panel.navigation', [
            ['label' => 'Reports', 'url' => '/staff/reports', 'active' => false],
            ['label' => 'Settings', 'url' => '/staff/settings', 'active' => true],
        ]);
});

it('runs application middleware on panel pages and the redirect', function (): void {
    Route::aliasMiddleware('panel-access', PanelAccessMiddleware::class);

    Panel::make('admin')->middleware(['panel-access'])->register();

    $this->get('/admin')->assertForbidden();
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertForbidden();
    $this->get('/admin/dashboard', ['X-Inertia' => 'true', 'X-Panel-Access' => 'allowed'])->assertOk();
});

it('accepts page classes and instances and uses their overridden getters', function (): void {
    Panel::make('admin')->pages([Settings::class, Page::make('help')->title('Help')])->register();
    Panel::make('app')->pages([
        Settings::make()->title('Ignored title')->schema([Text::make('Ignored schema')]),
    ])->register();

    $this->get('/admin')->assertHeader('Location', '/admin/settings');

    foreach (['admin', 'app'] as $panel) {
        $this->get("/{$panel}/settings", ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('props.page.title', 'Site settings')
            ->assertJsonCount(1, 'props.page.schema')
            ->assertJsonPath('props.page.schema.0.props.content', 'Configure your workspace.')
            ->assertJsonPath('props.panel.navigation.0.label', 'Site settings');
    }

    $this->get('/admin/help', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.title', 'Help')
        ->assertJsonPath('props.panel.navigation.1.active', true);
});

it('rejects duplicate page slugs before registering routes', function (): void {
    expect(fn () => Panel::make('admin')->pages([Settings::class, Page::make('settings')])->register())
        ->toThrow(LogicException::class, 'Panel [admin] has more than one page with the slug [settings].');

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertNotFound();
});

it('rejects duplicate panel IDs without replacing the registered panel', function (): void {
    Panel::make('admin')->brandName('Original')->register();

    expect(fn () => Panel::make('admin')->path('other')->brandName('Replacement')->register())
        ->toThrow(LogicException::class, 'More than one panel has the ID [admin].');

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.panel.brandName', 'Original');
    $this->get('/other/dashboard', ['X-Inertia' => 'true'])->assertNotFound();
});

it('serves panel pages and request callbacks through Laravel cached routes', function (): void {
    Panel::make('admin')->pages([Reports::class])->register();

    $routes = Route::getRoutes();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }

    Route::setCompiledRoutes($routes->compile());

    $this->get('/admin')->assertRedirect('/admin/weekly-reports')->assertHeader('Location', '/admin/weekly-reports');

    foreach (['First', 'Second'] as $content) {
        $this->get('/admin/weekly-reports', ['X-Inertia' => 'true', 'X-Content' => $content])->assertOk()
            ->assertJsonPath('props.page.title', 'weekly-reports')
            ->assertJsonPath('props.panel.navigation.0.active', true)
            ->assertJsonPath('props.page.schema.0.props.content', $content);
    }
});

class PanelAccessMiddleware
{
    public function handle(Request $request, Closure $next): mixed
    {
        abort_unless($request->header('X-Panel-Access') === 'allowed', 403);

        return $next($request);
    }
}

class RoutedRecord
{
    public function __construct(public string $id) {}
}

class Settings extends Page
{
    public function getTitle(): string
    {
        return 'Site settings';
    }

    public function getSchema(): array
    {
        return [Text::make('Configure your workspace.')];
    }
}

class Reports extends Page
{
    public function getSlug(): string
    {
        return 'weekly-reports';
    }

    public function getSchema(): array
    {
        return [Text::make(static fn (Context $context): string => $context->request->header('X-Content', 'Ready'))];
    }
}

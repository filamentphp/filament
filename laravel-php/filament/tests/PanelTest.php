<?php

use Filament\Actions\Action;
use Filament\Alignment;
use Filament\Auth\Pages\Login;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Filament\Auth\Pages\Register;
use Filament\Context;
use Filament\Contracts\Collapsible;
use Filament\Contracts\HasIcon;
use Filament\Contracts\HasLabel;
use Filament\Expression;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Heroicon;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Notification;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Center;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\SimplePage;
use Filament\Upload;
use Filament\VerticalAlignment;
use Filament\Width;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Middleware;

it('carries popups from a controller across redirects without replaying them on reload', function (): void {
    Panel::make('admin')
        ->notificationDuration(8500)
        ->notificationsAlignment(Alignment::Start)
        ->notificationsVerticalAlignment(VerticalAlignment::End)
        ->register();

    Route::middleware('web')->get('/publish', static function () {
        Notification::make('post')->title('Published')->success()->persistent()->send();
        Notification::make()->title('Indexed')->send();

        return redirect('/admin');
    });

    $this->get('/publish')->assertRedirect('/admin');
    $this->get('/admin')->assertRedirect('/admin/dashboard');
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])
        ->assertJsonPath('props.panel.notifications', ['duration' => 8500, 'alignment' => 'start', 'verticalAlignment' => 'end'])
        ->assertJsonPath('flash.filamentNotifications.0', ['title' => 'Published', 'status' => 'success', 'id' => 'post', 'persistent' => true])
        ->assertJsonPath('flash.filamentNotifications.1.title', 'Indexed')
        ->assertJsonPath('flash.filamentNotifications.1.id', static fn (string $id): bool => filled($id));
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertJsonMissingPath('flash.filamentNotifications');
});

it('has a method call from older assets reload the page without losing flashed data', function (): void {
    Panel::make('admin')->register();
    Inertia::version('new');

    Route::middleware('web')->get('/publish', static function () {
        Inertia::flash('status', 'Published');

        return redirect('/admin/dashboard');
    });

    $this->get('/publish');
    $this->postJson('/admin/dashboard', ['component' => 'form', 'method' => 'submit'], ['X-Inertia-Version' => 'old'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'http://localhost/admin/dashboard')
        ->assertHeader('X-Inertia-Version', 'new');
    $this->get('/admin/dashboard', ['X-Inertia' => 'true', 'X-Inertia-Version' => 'new'])
        ->assertJsonPath('flash.status', 'Published');
});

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
            'brandName' => 'Laravel',
            'navigation' => [['items' => [['label' => 'Dashboard', 'url' => '/admin/dashboard', 'active' => true]]]],
        ])
        ->assertJsonPath('props.page', [
            'title' => 'Dashboard',
            'heading' => 'Dashboard',
            'methodsUrl' => '/admin/dashboard',
            'schema' => [],
            'errorNotifications' => [
                419 => ['title' => 'This page has expired', 'body' => 'Reload the page to continue.'],
                '' => ['title' => 'Error while loading page', 'body' => 'There was an error while attempting to load this page. Please try again later.'],
            ],
        ]);

    expect(route('filament.admin.home', absolute: false))->toBe('/admin');
    expect(route('filament.admin.pages.dashboard', absolute: false))->toBe('/admin/dashboard');
    expect(route('filament.admin.pages.dashboard.methods', absolute: false))->toBe('/admin/dashboard');
});

it('resolves links and counts for each user and checks page access again on every request', function (): void {
    Panel::make('shop')->pages([
        Page::make('staff')->authorizeAccess(static fn (GenericUser $user): Response => $user->staff ? Response::allow() : Response::denyAsNotFound())
            ->navigationGroup('Staff')->navigationBadge(static fn (GenericUser $user): int => $user->staff ? 1 : throw new LogicException)
            ->content([Form::make('details')->schema([TextInput::make('name')])]),
        Page::make('archive')->registerNavigation(static fn (GenericUser $user): bool => $user->staff),
        Page::make('orders')->navigationParentItem('manage')->navigationBadge(static fn (GenericUser $user): int => $user->orders),
    ])->navigationItems([
        NavigationItem::make('Help')->url('/help')->visible(static fn (GenericUser $user): bool => $user->staff),
        NavigationItem::make('Manage')->key('manage')->childItems([NavigationItem::make('Export')->url('/export')->sort(2)]),
    ])->register();

    $this->actingAs(new GenericUser(['id' => 1, 'staff' => true, 'orders' => 7]));
    $this->get('/shop/staff', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.panel.navigation.0.items.*.label', ['Help', 'Manage', 'Archive'])
        ->assertJsonPath('props.panel.navigation.0.items.1.childItems.0.badge', '7')
        ->assertJsonPath('props.panel.navigation.1.items.0.active', true);

    $this->actingAs(new GenericUser(['id' => 2, 'staff' => false, 'orders' => 0]));
    $this->get('/shop')->assertRedirect('/shop/orders');
    $this->get('/shop/archive', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonCount(1, 'props.panel.navigation')
        ->assertJsonPath('props.panel.navigation.0.items.*.label', ['Manage'])
        ->assertJsonPath('props.panel.navigation.0.items.0.childItems.*.label', ['Orders', 'Export'])
        ->assertJsonPath('props.panel.navigation.0.items.0.childItems.0.badge', '0');
    $this->get('/shop/staff')->assertNotFound();
    $this->postJson('/shop/staff', ['component' => 'details', 'method' => 'submit', 'state' => ['name' => 'New']])->assertNotFound();
    $this->post('/shop/staff', ['name' => 'New'], ['X-Filament-Form' => 'details'])->assertNotFound();
});

it('marks only the current child and resolves custom activity afresh for each menu', function (): void {
    $orders = Page::make('orders')->navigationParentItem('Sales');
    $export = NavigationItem::make('Export')->url('/export')->activeWhen(static fn (GenericUser $user): bool => $user->exporting);
    $panel = Panel::make('shop')->pages([$orders])->navigationItems([
        NavigationItem::make('Sales')->childItems(collect([$export])),
    ]);

    $this->actingAs(new GenericUser(['id' => 1, 'exporting' => false]));
    $parent = $panel->getNavigation($orders)[0]['items'][0];
    expect($parent->isActive())->toBeFalse()
        ->and($parent->hasActiveChildItems())->toBeTrue()
        ->and($parent->getChildItems()[0]->isActive())->toBeFalse()
        ->and($parent->getChildItems()[1]->isActive())->toBeTrue();

    $this->actingAs(new GenericUser(['id' => 2, 'exporting' => true]));
    $parent = $panel->getNavigation()[0]['items'][0];
    expect($parent->getChildItems()[0]->isActive())->toBeTrue()
        ->and($parent->getChildItems()[0]->activeWhen(null)->isActive())->toBeFalse();
});

it('never redirects home to a custom link or denied page', function (): void {
    $denied = Page::make('billing')->authorizeAccess(Response::deny());
    $help = NavigationItem::make('Help')->url('/admin');
    Panel::make('admin')->pages([$denied, Page::make('reports')->registerNavigation(false)])->navigationItems([$help])->register();
    Panel::make('staff')->pages([$denied])->navigationItems([$help])->register();
    Panel::make('links')->pages([])->navigationItems([$help])->register();

    $this->get('/admin')->assertRedirect('/admin/reports');
    $this->get('/staff')->assertForbidden();
    $this->get('/links')->assertForbidden();
});

it('skips unlisted page policies when a public destination is available', function (): void {
    Panel::make('news')->pages([
        Page::make('reports')->registerNavigation(false)->authorizeAccess(static fn (GenericUser $user): Response => Response::allow()),
        Page::make('latest')->navigationParentItem('0'),
    ])->navigationItems([
        NavigationItem::make('Stories')->group('')->parentItem(static fn (): string => ' ')->key('0'),
    ])->register();

    $this->get('/news')->assertRedirect('/news/latest');
    $this->get('/news/latest', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonMissingPath('props.panel.navigation.0.label')
        ->assertJsonPath('props.panel.navigation.0.items.0.childItems.0.active', true);
    $this->getJson('/news/reports')->assertUnauthorized();
});

it('registers simple page classes and instances alongside ordinary pages', function (): void {
    Panel::make('admin')->pages([
        Onboarding::class,
        Page::make('dashboard'),
        SimplePage::make('welcome')->registerNavigation(),
    ])->register();

    $this->get('/admin')->assertRedirect('/admin/dashboard');
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])
        ->assertJsonMissingPath('props.page.simple')
        ->assertJsonCount(2, 'props.panel.navigation.0.items')
        ->assertJsonPath('props.panel.navigation.0.items.1.url', '/admin/welcome');
    $this->get('/admin/onboarding', ['X-Inertia' => 'true'])
        ->assertJsonPath('props.page.simple', true)
        ->assertJsonPath('props.page.schema.0.schema.0.props.content', 'Welcome');
});

it('rejects uploads and collections on forms that `submitDirectly()`', function (): void {
    foreach ([
        FileUpload::make('documents'),
        Repeater::make('documents')->schema([TextInput::make('name')]),
        Text::make('Files')->key('documents')->upload(Upload::make('files')),
    ] as $component) {
        $form = Form::make('project')->submitDirectly()->schema([Center::make()->schema([$component])]);

        expect(static fn () => Page::make('create')->content([$form])->validate())
            ->toThrow(LogicException::class, 'Component [project.documents] needs an ordinary form');
    }
});

it('can `submitDirectly()` without syncing or flashing the input', function (): void {
    $submissions = [];
    Panel::make('admin')->pages([
        Page::make('join')->content([
            Form::make('invitation')->submitDirectly()
                ->schema([TextInput::make('code')->required()->minLength(5)])
                ->submitUsing(static function (array $data) use (&$submissions): void {
                    $submissions[] = $data;
                }),
        ]),
        SimplePage::make('welcome')->content([Form::make('project')->submitDirectly()->submitDirectly(false)]),
    ])->register();

    $routes = Route::getRoutes();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }
    Route::setCompiledRoutes($routes->compile());

    $this->get('/admin/welcome', ['X-Inertia' => 'true'])->assertJsonMissingPath('props.page.schema.0.props.submitDirectly');
    $url = '/admin/join?project=harbour';
    $this->get($url, ['X-Inertia' => 'true'])
        ->assertJsonPath('props.page.methodsUrl', $url)
        ->assertJsonPath('props.page.schema.0.props.submitDirectly', true)
        ->assertJsonMissingPath('props.page.simple');
    $this->withHeader('X-Filament-Form', 'invitation');
    $this->post($url, ['code' => 'no'])->assertSessionHasErrors('code')->assertSessionMissing('_old_input');
    $this->postJson($url, ['code' => 'harbour', 'ignored' => array_fill(0, 999, 0)])->assertStatus(413);
    $this->postJson($url, ['code' => 'harbour', 'ignored' => 'extra'])->assertRedirect($url);
    expect($submissions)->toBe([['code' => 'harbour']]);
});

it('applies only the last width setting to a centered schema', function (): void {
    $width = Expression::when(Expression::state('layout')->is('wide'), Width::Large, Width::Small);

    Panel::make('admin')->pages([Page::make('projects')->content([
        Form::make('project')->schema([
            TextInput::make('layout')->default('wide'),
            Center::make()->maxWidth(Width::Medium)->maxWidth(static fn (Get $get): Width => $get('layout') === 'wide' ? Width::Large : Width::Small),
            Center::make()->maxWidth($width),
            Center::make()->maxWidth($width)->maxWidth(null),
            Center::make()->maxWidth(static fn (): string => '  '),
        ]),
    ])])->register();

    $this->get('/admin/projects', ['X-Inertia' => 'true'])
        ->assertJsonPath('props.page.schema.0.schema.1.props.maxWidth', 'lg')
        ->assertJsonPath('props.page.schema.0.schema.2.props.maxWidth', 'lg')
        ->assertJsonPath('props.page.schema.0.schema.2.expressions.maxWidth.if.2.value', 'sm')
        ->assertJsonMissingPath('props.page.schema.0.schema.3.props.maxWidth')
        ->assertJsonMissingPath('props.page.schema.0.schema.3.expressions.maxWidth')
        ->assertJsonMissingPath('props.page.schema.0.schema.4.props.maxWidth');
});

it('only registers account pages through the panel authentication features', function (): void {
    $panel = Panel::make('staff');

    expect(static fn (): Panel => $panel->pages([Login::class]))->toThrow(LogicException::class, 'pages()');

    $login = Login::make();
    app()->instance(SimplePage::class, $login);

    expect(static fn (): Panel => $panel->pages([$login]))->toThrow(LogicException::class, 'pages()');
    expect(static fn (): Panel => $panel->pages([SimplePage::class]))->toThrow(LogicException::class, 'pages()');

    app()->bind(Page::class, static fn (): Login => $login);

    expect(static fn () => Panel::make('admin')->register())->toThrow(LogicException::class, 'pages()');
});

it('configures fresh login fields and subheadings for each panel and request', function (): void {
    $email = TextInput::make('email')->label('Email');
    $message = Text::make('Sign in');
    $login = new class extends Login
    {
        public function configureForm(Schema $schema): Schema
        {
            $schema->getComponents()[0]->label($this->panel->getBrandName() . ' email');

            return $schema->components([...$schema->getComponents(), $this->getPasswordFormComponent()]);
        }

        public function configureSubheadingSchema(Schema $schema): Schema
        {
            $schema->getComponents()[0]->content($this->panel->getBrandName());

            return Schema::center($schema);
        }
    };
    $login->title('Log in')->heading('Welcome back')->form([$email])->subheading('Ignored')->subheading([$message]);
    Panel::make('staff')->brandName('Staff')->login($login)->passwordReset()->canAccessPanel(true)->register();
    Panel::make('client')->brandName('Client')->login($login)->canAccessPanel(true)->register();
    Panel::make('app')->login(Login::make()->form([$email])->subheading([$message]))->canAccessPanel(true)->register();

    $card = 'props.page.schema.0.schema.0.schema';

    foreach (['staff', 'client', 'staff'] as $panel) {
        $this->get("/{$panel}/login", ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('props.page.title', 'Log in')
            ->assertJsonPath("{$card}.0.props.heading", 'Welcome back')
            ->assertJsonPath("{$card}.0.schema.0.props.content", ucfirst($panel))
            ->assertJsonPath("{$card}.1.schema.0.props.label", ucfirst($panel) . ' email')
            ->assertJsonPath("{$card}.1.schema.1.props.name", 'password');
    }

    $this->get('/app/login', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath("{$card}.0.schema.0.props.content", 'Sign in')
        ->assertJsonPath("{$card}.1.schema.0.props.label", 'Email');
});

it('distinguishes empty account schemas from restoring the defaults', function (): void {
    Panel::make('staff')->canAccessPanel(true)
        ->login(Login::make()->form([])->subheading([]))
        ->registration(Register::make()->subheading([])->subheading('Join our team'))
        ->passwordReset(RequestPasswordReset::make()->content(['Contact support']), ResetPassword::make()->form([])->form(null)->subheading([])->subheading(null))
        ->register();

    $headers = ['X-Inertia' => 'true'];
    $card = 'props.page.schema.0.schema.0.schema';
    $this->get('/staff/login', $headers)->assertOk()
        ->assertJsonMissingPath("{$card}.0.schema")
        ->assertJsonMissingPath("{$card}.1.schema.0.props.name");
    $this->get('/staff/register', $headers)->assertOk()
        ->assertJsonPath("{$card}.0.schema.0.props.content", 'Join our team');
    $this->get('/staff/password-reset/request', $headers)->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', 'Contact support');
    $this->get('/staff/password-reset/reset?token=link', $headers)->assertOk()
        ->assertJsonPath("{$card}.0.schema.0.props.url", '/staff/login')
        ->assertJsonPath("{$card}.1.props.state.token", 'link');
});

it('requires an access decision for built-in login and rejects conflicting page routes', function (): void {
    expect(static fn () => Panel::make('staff')->login()->register())
        ->toThrow(LogicException::class, 'canAccessPanel()');
    expect(static fn () => Panel::make('staff')->login()->registration()->login(false)->register())
        ->toThrow(LogicException::class, 'login()');
    expect(static fn () => Panel::make('staff')->login()->canAccessPanel(true)->pages([Page::make('login')])->register())
        ->toThrow(LogicException::class, 'login');

    foreach (['_files/download', '/_files/download'] as $slug) {
        expect(static fn () => Panel::make('staff')->pages([Page::make($slug)])->register())
            ->toThrow(LogicException::class, '_files/');
    }

});

it('requires panel access and a verifiable user model for `emailVerification()` without `login()`', function (): void {
    config(['auth.providers.users.model' => GenericUser::class]);

    expect(static fn () => Panel::make('staff')->emailVerification()->register())
        ->toThrow(LogicException::class, 'canAccessPanel()');
    expect(static fn () => Panel::make('staff')->canAccessPanel(true)->emailVerification()->register())
        ->toThrow(LogicException::class, 'MustVerifyEmail');
});

it('still requires `login()` for registration and password resets with `emailVerification()`', function (): void {
    expect(static fn () => Panel::make('staff')->canAccessPanel(true)->emailVerification()->registration()->register())
        ->toThrow(LogicException::class, 'login()');
    expect(static fn () => Panel::make('staff')->canAccessPanel(true)->emailVerification()->passwordReset()->register())
        ->toThrow(LogicException::class, 'login()');
});

it('keeps disabled account routes absent and runs application middleware on the remaining routes after caching', function (): void {
    Panel::make('staff')
        ->middleware([PanelAccessMiddleware::class])
        ->login()
        ->registration()->registration(false)
        ->passwordReset()->passwordReset(false)
        ->canAccessPanel(static fn (): bool => true)
        ->register();

    $routes = Route::getRoutes();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }
    Route::setCompiledRoutes($routes->compile());

    $this->get('/staff/login')->assertForbidden();
    $this->post('/staff/login')->assertForbidden();
    Inertia::share('auth', ['user' => null]);
    $this->get('/staff/login', ['X-Panel-Access' => 'allowed', 'X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.auth', ['user' => null])
        ->assertJsonPath('component', 'filament/Page')
        ->assertJsonPath('props.page.simple', true)
        ->assertJsonPath('props.page.methodsUrl', '/staff/login')
        ->assertJsonMissingPath('props.page.schema.0.schema.0.schema.0.schema')
        ->assertJsonMissingPath('props.page.schema.0.schema.0.schema.1.schema.1.schema');
    $this->get('/staff/register')->assertNotFound();
    $this->post('/staff/password-reset/request')->assertNotFound();
});

it('respects field autofocus overrides on both password reset pages', function (): void {
    Panel::make('staff')
        ->login()
        ->canAccessPanel(true)
        ->revealablePasswords(static fn (Get $get): bool => ! $get('email'))
        ->passwordReset(StaffRequestPasswordReset::class, StaffResetPassword::class)
        ->register();

    $headers = ['X-Inertia' => 'true'];
    $this->get('/staff/password-reset/request', $headers)->assertOk()
        ->assertJsonPath('props.page.heading', 'Reset your Laravel staff password')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.schema.0.props.name', 'email')
        ->assertJsonMissingPath('props.page.schema.0.schema.0.schema.1.schema.0.props.autofocus');
    $this->get('/staff/password-reset/reset?email=asha@example.com', $headers)->assertOk()
        ->assertJsonPath('props.page.schema.1.schema.1.props.name', 'password')
        ->assertJsonPath('props.page.schema.1.schema.1.props.revealable', true)
        ->assertJsonPath('props.page.schema.1.schema.2.props.revealable', false)
        ->assertJsonMissingPath('props.page.schema.1.schema.1.props.autofocus');
});

it('can customize just the reset page and fill its fields from the current request', function (): void {
    Panel::make('staff')
        ->passwordReset(resetAction: StaffResetPassword::class)
        ->login()
        ->canAccessPanel(true)
        ->path('office')
        ->register();

    $headers = ['X-Inertia' => 'true'];
    $this->get('/office/login', $headers)->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.schema.1.schema.0.schema.0.props.url', '/office/password-reset/request');
    $this->get('/office/password-reset/request', $headers)->assertOk()
        ->assertJsonPath('props.page.title', 'Forgot password?');

    foreach (['asha@example.com', 'ben@example.com', ''] as $email) {
        $this->get('/office/password-reset/reset?token=link&email=' . $email, $headers)->assertOk()
            ->assertJsonPath('props.page.schema.1.props.state.token', 'link')
            ->assertJsonPath('props.page.schema.1.schema.3.type', 'hidden')
            ->assertJsonPath('props.page.schema.0.props.heading', 'Choose a staff password')
            ->assertJsonPath('props.page.schema.1.props.state.email', $email)
            ->assertJsonPath('props.page.schema.1.schema.0.props.readOnly', $email !== '')
            ->assertJsonPath('props.page.methodsUrl', '/office/password-reset/reset');
    }
});

it('sets the password reveal default across account forms on each request', function (): void {
    Panel::make('staff')->login()->registration()->passwordReset()->canAccessPanel(true)
        ->revealablePasswords(static fn (Request $request): bool => $request->hasHeader('X-Reveal'))->register();

    foreach (['login' => [1], 'register' => [2, 3], 'password-reset/reset' => [1, 2]] as $path => $fields) {
        foreach ([false, true] as $reveal) {
            $response = $this->get("/staff/{$path}", ['X-Inertia' => 'true', ...($reveal ? ['X-Reveal' => 'yes'] : [])])->assertOk();

            foreach ($fields as $index) {
                $response->assertJsonPath("props.page.schema.0.schema.0.schema.1.schema.{$index}.props.revealable", $reveal);
            }
        }
    }
});

it('limits repeated login submissions across panels and returns the error to the Inertia form', function (): void {
    Panel::make('staff')->login()->canAccessPanel(true)->register();
    Panel::make('app')->login()->canAccessPanel(true)->register();

    foreach (range(1, 6) as $attempt) {
        $this->postJson('/staff/login', ['email' => 'asha@example.com'])->assertUnprocessable();
    }

    $this->postJson('/app/login', ['email' => 'Asha@example.com'])->assertTooManyRequests();
    $this->from('/app/login')->post('/app/login', ['email' => 'asha@example.com'], ['X-Inertia' => 'true'])
        ->assertRedirect('/app/login')->assertSessionHasErrors('rateLimit');
    $this->postJson('/app/login', ['email' => 'ben@example.com'])->assertUnprocessable();
});

it('keeps page query inputs in the advertised method URL for record resolution through cached routes', function (): void {
    Panel::make('admin')->path('staff')->pages([Page::make('edit')->content([
        Form::make('form')
            ->subject(static fn (Request $request): RoutedRecord => new RoutedRecord($request->query('record')))
            ->schema([
                TextInput::make('title'),
                Text::make(static fn (RoutedRecord $subject): string => $subject->id),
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
        ->assertJsonPath('props.panel.navigation', [['items' => [
            ['label' => 'Reports', 'url' => '/staff/reports', 'active' => false],
            ['label' => 'Settings', 'url' => '/staff/settings', 'active' => true],
        ]]]);
});

it('sorts, groups and hides navigation items and sends page headings', function (): void {
    config(['app.name' => 'Acme']);

    Panel::make('admin')->pages([
        Page::make('site-settings')->navigationGroup('Settings')->navigationIcon('heroicon-o-cog')->activeNavigationIcon('heroicon-s-cog'),
        Page::make('billing')->navigationGroup('Settings')->navigationSort(-2),
        Page::make('reports')->navigationLabel('All reports')->navigationIcon(Heroicon::ChartBar)->navigationSort(2),
        Page::make('audit')->registerNavigation(false),
        Page::make('home')->title('Overview')->heading('Welcome back')->subheading('Here is what changed.')->navigationSort(1),
        Page::make('help'),
    ])->register();

    $this->get('/admin/site-settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.panel.brandName', 'Acme')
        ->assertJsonPath('props.page.title', 'Site Settings')
        ->assertJsonPath('props.page.heading', 'Site Settings')
        ->assertJsonMissingPath('props.page.subheading')
        ->assertJsonPath('props.panel.navigation', [
            ['items' => [
                ['label' => 'Help', 'url' => '/admin/help', 'active' => false],
                ['label' => 'Overview', 'url' => '/admin/home', 'active' => false],
                ['label' => 'All reports', 'url' => '/admin/reports', 'icon' => 'heroicon-chart-bar', 'active' => false],
            ]],
            ['label' => 'Settings', 'items' => [
                ['label' => 'Billing', 'url' => '/admin/billing', 'active' => false],
                ['label' => 'Site Settings', 'url' => '/admin/site-settings', 'icon' => 'heroicon-s-cog', 'active' => true],
            ]],
        ]);

    $this->get('/admin/home', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.title', 'Overview')
        ->assertJsonPath('props.page.heading', 'Welcome back')
        ->assertJsonPath('props.page.subheading', 'Here is what changed.')
        ->assertJsonPath('props.panel.navigation.1.items.1.icon', 'heroicon-o-cog');
    // A page hidden from navigation is still served, and the panel path goes to the first navigation item.
    $this->get('/admin/audit', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.title', 'Audit');
    $this->get('/admin')->assertRedirect('/admin/help');

    Panel::make('staff')->pages([Page::make('audit')->registerNavigation(false), Page::make('reports')])->register();
    $this->get('/staff')->assertRedirect('/staff/reports');
    Panel::make('hidden')->pages([Page::make('audit')->registerNavigation(false)])->register();
    $this->get('/hidden')->assertRedirect('/hidden/audit');

    // A numeric group label stays a label after the ungrouped pages are placed first.
    Panel::make('archive')->pages([Page::make('report')->navigationGroup('2024'), Page::make('help')])->register();
    $this->get('/archive/help', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.panel.navigation.1.label', '2024');
});

it('orders navigation groups and takes their labels and icons from `navigationGroups()` and enums', function (): void {
    Panel::make('admin')
        ->navigationGroups(['team' => NavigationGroup::make('Your team')->icon(Heroicon::OutlinedUsers), 'Reports'])
        ->pages([
            Page::make('help')->navigationGroup('Support'),
            Page::make('billing')->navigationGroup('Reports'),
            Page::make('members')->navigationGroup('team'),
        ])
        ->register();

    // Registered groups come in their order, matched by key or label, and other groups follow.
    $this->get('/admin/help', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.panel.navigation', [
            ['key' => 'team', 'label' => 'Your team', 'icon' => 'heroicon-o-users', 'items' => [['label' => 'Members', 'url' => '/admin/members', 'active' => false]]],
            ['label' => 'Reports', 'items' => [['label' => 'Billing', 'url' => '/admin/billing', 'active' => false]]],
            ['label' => 'Support', 'items' => [['label' => 'Help', 'url' => '/admin/help', 'active' => true]]],
        ]);

    // Enum groups take their label and icon from the case, and follow the order of the cases.
    Panel::make('staff')->pages([
        Page::make('preferences')->navigationGroup(PanelTestNavigationGroup::Settings),
        Page::make('posts')->navigationGroup(PanelTestNavigationGroup::Content),
    ])->register();

    $this->get('/staff/posts', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.panel.navigation.0.label', 'Content')
        ->assertJsonMissingPath('props.panel.navigation.0.icon')
        ->assertJsonPath('props.panel.navigation.0.collapsible', false)
        ->assertJsonPath('props.panel.navigation.1.collapsed', true)
        ->assertJsonPath('props.panel.navigation.1.label', 'Site settings')
        ->assertJsonPath('props.panel.navigation.1.icon', 'heroicon-o-cog-6-tooth');

    Panel::make('store')->pages([
        Page::make('preferences')->navigationGroup(PanelTestNavigationGroup::Settings),
        Page::make('billing')->navigationGroup(PanelTestStoreGroup::Settings),
        Page::make('team')->navigationGroup('Settings'),
    ])->register();

    $groups = $this->get('/store/team', ['X-Inertia' => 'true'])->assertOk()->json('props.panel.navigation');
    $keys = array_map(static fn (array $group): string => $group['key'] ?? $group['label'], $groups);
    expect(array_unique($keys))->toHaveCount(3);

    // Registering the enum class lets a group set as a string match a case by its name.
    Panel::make('editor')->navigationGroups(PanelTestNavigationGroup::class)->pages([
        Page::make('preferences')->navigationGroup('Settings'),
        Page::make('posts')->navigationGroup('Drafts'),
    ])->register();

    $this->get('/editor/posts', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.panel.navigation.0.label', 'Site settings')
        ->assertJsonPath('props.panel.navigation.1.label', 'Drafts');

    expect(fn (): Panel => Panel::make('broken')->navigationGroups('MissingNavigationGroup'))
        ->toThrow(LogicException::class, 'Enum class [MissingNavigationGroup] does not exist for navigation groups.');
});

it('runs application middleware on panel pages and the redirect', function (): void {
    Route::aliasMiddleware('panel-access', PanelAccessMiddleware::class);

    Panel::make('admin')->middleware(['panel-access'])->register();

    $this->get('/admin')->assertForbidden();
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertForbidden();
    $this->get('/admin/dashboard', ['X-Inertia' => 'true', 'X-Panel-Access' => 'allowed'])->assertOk();
});

it('uses runtime configuration and middleware for methods after route caching', function (): void {
    Route::aliasMiddleware('panel-access', PanelAccessMiddleware::class);
    Panel::make('admin')->middleware(['panel-access'])->pages([Page::make('settings')->content([
        Form::make('profile')->schema([TextInput::make('name')->required()]),
    ])])->register();
    $routes = Route::getRoutes();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }
    Route::setCompiledRoutes($routes->compile());

    $request = ['component' => 'profile', 'method' => 'submit', 'state' => ['name' => 'Dan']];
    $this->postJson('/admin/settings', $request)->assertForbidden();
    $this->postJson('/admin/settings', $request, ['X-Panel-Access' => 'allowed'])->assertOk()->assertJsonStructure(['submitted']);
    expect(route('filament.admin.pages.settings.methods', absolute: false))->toBe('/admin/settings');
});

it('replaces only the selected panel middleware group while retaining additions and native protections', function (bool $cached): void {
    $this->app['env'] = 'local';
    $this->app->make(Kernel::class)->pushMiddleware(PanelMiddlewareTrace::class . ':global');
    Route::middlewareGroup('staff-web', [
        ...Route::getMiddlewareGroups()['web'],
        Middleware::class,
        PanelMiddlewareTrace::class . ':base',
    ]);
    Route::pushMiddlewareToGroup('web', 'auth');
    Route::middlewareGroup('empty', []);

    Panel::make('admin')->register();
    Panel::make('bare')->middlewareGroup('empty')->middleware([PanelMiddlewareTrace::class . ':bare'])->register();
    Panel::make('staff')
        ->middleware([PanelMiddlewareTrace::class . ':first', PanelAccessMiddleware::class])
        ->middlewareGroup('unused')
        ->middlewareGroup('staff-web')
        ->middleware([PanelMiddlewareTrace::class . ':second'])
        ->pages([Page::make('settings')->content([
            Form::make('settings')
                ->fillUsing(static fn (Request $request): array => ['name' => $request->session()->get('staff.name', 'Initial')])
                ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('staff.name', $data['name']))
                ->schema([TextInput::make('name')]),
        ])])
        ->register();

    if ($cached) {
        $routes = Route::getRoutes();

        foreach ($routes as $route) {
            $route->prepareForSerialization();
        }
        Route::setCompiledRoutes($routes->compile());
    }

    $this->getJson('/admin')->assertUnauthorized();
    $this->getJson('/admin/dashboard')->assertUnauthorized();
    $this->postJson('/admin/dashboard', [], ['Sec-Fetch-Site' => 'same-origin'])->assertUnauthorized();
    $this->get('/bare')->assertRedirect('/bare/dashboard')->assertHeader('X-Middleware-Trace', 'global,bare');
    $this->getJson('/staff')->assertForbidden();
    $this->getJson('/staff/settings')->assertForbidden();
    $this->postJson('/staff/settings', [], ['Sec-Fetch-Site' => 'same-origin'])->assertForbidden();

    $headers = ['X-Panel-Access' => 'allowed', 'Sec-Fetch-Site' => 'same-origin'];
    $this->get('/staff', $headers)->assertRedirect('/staff/settings')->assertHeader('X-Middleware-Trace', 'global,base,first,second');
    $this->get('/staff/settings', [...$headers, 'X-Inertia' => 'true'])->assertOk()
        ->assertHeader('X-Middleware-Trace', 'global,base,first,second')
        ->assertJsonPath('props.page.schema.0.props.state.name', 'Initial');

    $body = ['component' => 'settings', 'method' => 'submit', 'state' => ['name' => 'North Studio']];
    $this->postJson('/staff/settings', $body, ['X-Panel-Access' => 'allowed'])->assertStatus(419);
    $this->postJson('/staff/settings', $body, $headers)->assertOk()
        ->assertHeader('X-Middleware-Trace', 'global,base,first,second')->assertSessionHas('staff.name', 'North Studio');
    $this->get('/staff/settings', [...$headers, 'X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.name', 'North Studio');
    $this->postJson('/staff/settings', $body, [...$headers, 'X-Inertia' => 'true'])->assertBadRequest();
    $this->post('/staff/settings', [], [...$headers, 'Accept' => 'application/json'])->assertStatus(415);
    $this->postJson('/staff/settings', [...$body, 'padding' => str_repeat('x', 512 * 1024)], $headers)->assertStatus(413);
})->with(['uncached' => false, 'cached' => true]);

it('accepts page classes and instances and uses their overridden getters', function (): void {
    Panel::make('admin')->pages([Settings::class, Page::make('help')->title('Help')])->register();
    Panel::make('app')->pages([
        Settings::make()->title('Ignored title')->content([Text::make('Ignored schema')]),
    ])->register();

    $this->get('/admin')->assertHeader('Location', '/admin/settings');

    foreach (['admin', 'app'] as $panel) {
        $this->get("/{$panel}/settings", ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('props.page.title', 'Site settings')
            ->assertJsonPath('props.page.schemaLayout', ['columns' => ['lg' => 2]])
            ->assertJsonCount(1, 'props.page.schema')
            ->assertJsonPath('props.page.schema.0.props.content', 'Configure your workspace.')
            ->assertJsonPath('props.panel.navigation.0.items.0.label', 'Site settings');
    }

    $this->get('/admin/help', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.title', 'Help')
        ->assertJsonPath('props.panel.navigation.0.items.1.active', true);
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

it('isolates fixed components when configuring a page for one panel', function (): void {
    $section = Section::make('Reports')->schema([Text::make('Summary')]);
    $page = new class('reports') extends Page
    {
        public function configureContent(Schema $schema): Schema
        {
            [$section, $form, $emptyState] = $schema->getComponents();
            $children = $section->getSchema()->getComponents();
            $children[0]->content('Staff summary');
            $section->schema([...$children, Text::make('Total')->key('total')]);
            $form->key('staff')->getSchema()->getComponents()[0]->default('Draft');
            $emptyState->key('staffReports');

            return $schema;
        }
    };
    $form = Form::make('reports')
        ->submitActionLabel(static fn (Form $component): string => "Save {$component->getKey()}")
        ->submitAction(static fn (Action $action): Action => $action->color('success'))
        ->schema([
            TextInput::make('status')->default('Published')->belowContent(static fn (?string $state): ?string => $state),
        ]);
    $emptyState = EmptyState::make('No reports')->key('allReports')
        ->footer(static fn (EmptyState $component): ?string => $component->getKey());
    Panel::make('app')->pages([Page::make('reports')->content([$section, $form, $emptyState])])->register();
    Panel::make('staff')->pages([$page->content([$section, $form, $emptyState])])->register();

    $this->get('/staff/reports', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonCount(2, 'props.page.schema.0.schema')
        ->assertJsonPath('props.page.schema.0.schema.0.props.content', 'Staff summary')
        ->assertJsonPath('props.page.schema.0.schema.1.props.content', 'Total')
        ->assertJsonPath('props.page.schema.1.schema.1.schema.0.props.label', 'Save staff')
        ->assertJsonPath('props.page.schema.1.schema.0.schema.0.schema.0.props.content', 'Draft')
        ->assertJsonPath('props.page.schema.2.schema.0.schema.0.props.content', 'staffReports');
    $this->get('/app/reports', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonCount(1, 'props.page.schema.0.schema')
        ->assertJsonPath('props.page.schema.0.schema.0.props.content', 'Summary')
        ->assertJsonPath('props.page.schema.1.schema.1.schema.0.props.label', 'Save reports')
        ->assertJsonPath('props.page.schema.1.schema.0.schema.0.schema.0.props.content', 'Published')
        ->assertJsonPath('props.page.schema.2.schema.0.schema.0.props.content', 'allReports');
});

it('evaluates visibility and upload settings on the configured field', function (): void {
    $receipt = TextInput::make('receipt')
        ->upload(Upload::make('receipts')->maxSize(2048))
        ->visible(static fn (Context $context, TextInput $component): bool => ! $component->isDisabled($context));
    $page = new class extends Page
    {
        public function configureContent(Schema $schema): Schema
        {
            $schema->getComponents()[0]->disabled()->getUpload()->maxSize(4096);

            return $schema;
        }
    };
    $configured = $page->content([$receipt])->getContent()->getComponents()[0];
    $context = new Context(Request::create('/'));

    expect($configured->isHidden($context))->toBeTrue()
        ->and($receipt->isHidden($context))->toBeFalse()
        ->and($configured->getUpload()->getMaxSize())->toBe(4096)
        ->and($receipt->getUpload()->getMaxSize())->toBe(2048);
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
            ->assertJsonPath('props.page.title', 'Weekly Reports')
            ->assertJsonPath('props.panel.navigation.0.items.0.active', true)
            ->assertJsonCount(2, 'props.page.schema')
            ->assertJsonPath('props.page.schema.0.props.content', 'Summary')
            ->assertJsonPath('props.page.schema.1.props.content', $content);
    }
});

class Onboarding extends SimplePage
{
    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([Center::make()->schema(['Welcome'])]);
    }
}

class StaffRequestPasswordReset extends RequestPasswordReset
{
    public function __construct(Panel $panel, Repository $config)
    {
        parent::__construct($panel);

        $this->heading("Reset your {$config->get('app.name')} {$this->panel->getId()} password");
    }

    protected function getEmailFormComponent(): TextInput
    {
        return parent::getEmailFormComponent()->autofocus(false);
    }
}

class StaffResetPassword extends ResetPassword
{
    protected function getPasswordFormComponent(): TextInput
    {
        return parent::getPasswordFormComponent()->autofocus(false)->revealable();
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            $this->getHeaderComponent()->heading('Choose a staff password'),
            $this->getFormContentComponent(),
        ]);
    }
}

class PanelAccessMiddleware
{
    public function handle(Request $request, Closure $next): mixed
    {
        abort_unless($request->header('X-Panel-Access') === 'allowed', 403);

        return $next($request);
    }
}

class PanelMiddlewareTrace
{
    public function handle(Request $request, Closure $next, string $name): mixed
    {
        $request->attributes->set('middlewareTrace', [...$request->attributes->get('middlewareTrace', []), $name]);

        $response = $next($request);
        $response->headers->set('X-Middleware-Trace', implode(',', $request->attributes->get('middlewareTrace')));

        return $response;
    }
}

class RoutedRecord
{
    public function __construct(
        public string $id,
    ) {}
}

class Settings extends Page
{
    public function getTitle(): string
    {
        return 'Site settings';
    }

    public function getContent(): Schema
    {
        return Schema::make()->columns(2)->components([Text::make('Configure your workspace.')]);
    }
}

class Reports extends Page
{
    protected array | Schema $content = ['Summary'];

    public function getSlug(): string
    {
        return 'weekly-reports';
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            ...$schema->getComponents(),
            Text::make(static fn (Context $context): string => $context->request->header('X-Content', 'Ready')),
        ]);
    }
}

enum PanelTestStoreGroup
{
    case Settings;
}

enum PanelTestNavigationGroup implements Collapsible, HasIcon, HasLabel
{
    case Content;

    case Settings;

    public function isCollapsible(): bool
    {
        return $this === self::Settings;
    }

    public function isCollapsed(): bool
    {
        return $this === self::Settings;
    }

    public function getLabel(): ?string
    {
        return $this === self::Settings ? 'Site settings' : null;
    }

    public function getIcon(): ?Heroicon
    {
        return $this === self::Settings ? Heroicon::OutlinedCog6Tooth : null;
    }
}

it('sends the page its error notifications by HTTP status code outside debug mode', function (): void {
    config(['app.debug' => false]);

    $reports = new class('reports') extends Page
    {
        protected function setUpErrorNotifications(): void
        {
            $this->registerErrorNotification(title: 'Report missing', statusCode: 404);
            $this->disabledErrorNotification(403);
        }
    };

    Panel::make('admin')
        ->registerErrorNotification(
            title: 'An error occurred',
            body: static fn (): string => 'Please try again.',
        )
        ->registerErrorNotification(title: 'Record not found', body: 'It may have been deleted.', statusCode: 404)
        ->hiddenErrorNotification(403)
        ->disabledErrorNotification(503)
        ->pages([
            Page::make('dashboard'),
            $reports,
            Page::make('audit')->errorNotifications(false),
        ])
        ->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])
        ->assertJsonPath('props.page.errorNotifications', [
            '' => ['title' => 'An error occurred', 'body' => 'Please try again.'],
            404 => ['title' => 'Record not found', 'body' => 'It may have been deleted.'],
            403 => ['hidden' => true],
            503 => ['disabled' => true],
            419 => ['title' => 'This page has expired', 'body' => 'Reload the page to continue.'],
        ]);
    $this->get('/admin/reports', ['X-Inertia' => 'true'])
        ->assertJsonPath('props.page.errorNotifications.404', ['title' => 'Report missing'])
        ->assertJsonPath('props.page.errorNotifications.403', ['disabled' => true])
        ->assertJsonPath('props.page.errorNotifications.503', ['disabled' => true]);
    $this->get('/admin/audit', ['X-Inertia' => 'true'])->assertJsonMissingPath('props.page.errorNotifications');

    config(['app.debug' => true]);

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertJsonMissingPath('props.page.errorNotifications');
});

it('leaves out error notifications when the panel turns them off', function (): void {
    Panel::make('admin')->errorNotifications(static fn (): bool => false)->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertJsonMissingPath('props.page.errorNotifications');
});

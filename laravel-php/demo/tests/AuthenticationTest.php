<?php

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Filament\Actions\Action;
use Filament\Auth\Events\Registered;
use Filament\Auth\Notifications\ResetPassword;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Auth\Pages\EmailVerification\EmailVerificationPrompt;
use Filament\Auth\Pages\Login;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Auth\Pages\Register;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Filament\Schema as FilamentSchema;
use Filament\Schemas\Components\Section;
use Illuminate\Auth\Events\Verified;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    Notification::fake();
    $password = Str::random(20);
    $this->credentials = ['email' => 'asha@example.com', 'password' => $password];
    $this->registration = [...$this->credentials, 'password_confirmation' => $password, 'name' => 'Asha'];
});

it('returns the demo admin to the requested page and shares the login across panels', function (): void {
    $this->seed(AdminSeeder::class);
    $this->seed(AdminSeeder::class);
    $this->get('/admin/projects')->assertRedirect('/admin/login');
    $this->postJson('/admin/projects')->assertUnauthorized();
    $this->post('/admin/login', ['email' => 'admin@example.com', 'password' => 'password'])->assertRedirect('/admin/projects');
    $this->assertAuthenticatedAs(User::where('email', 'admin@example.com')->sole());
    $this->get('/admin/projects')->assertOk();
    $this->get('/app/dashboard')->assertOk();
    $this->get('/account/dashboard')->assertOk();
    $this->post('/admin/logout')->assertRedirect('/admin/login');
    $this->get('/account/dashboard')->assertRedirect('/account/login');
});

it('reports a conflicting demo email without promoting the member', function (): void {
    $this->post('/account/register', [...$this->registration, 'email' => 'admin@example.com'])->assertRedirect('/account/email-verification/prompt');

    expect(fn () => $this->seed(AdminSeeder::class))->toThrow(RuntimeException::class, 'before seeding admin@example.com');
    expect(User::sole()->is_admin)->toBeFalse();
});

it('preserves the workspace administrator’s profile changes when reseeding', function (): void {
    $this->seed(AdminSeeder::class);
    $admin = User::where('email', 'admin@example.com')->sole();
    $admin->forceFill(['password' => Hash::make('changed password')])->save();
    $this->seed(AdminSeeder::class);

    $admin->forceFill(['email' => 'updated@example.com', 'email_verified_at' => null])->save();
    $this->seed(AdminSeeder::class);

    $this->assertDatabaseCount('users', 2);
    $this->assertDatabaseHas('users', ['id' => $admin->id, 'email' => 'updated@example.com', 'email_verified_at' => null]);
    expect($admin->organizations()->orderBy('slug')->pluck('slug')->all())->toBe(['north', 'south']);
    $this->post('/admin/login', ['email' => 'updated@example.com', 'password' => 'changed password']);
    $this->assertAuthenticatedAs($admin);
});

it('rejects conflicting workspace ownership without creating another administrator', function (): void {
    $this->seed(AdminSeeder::class);
    $admin = User::where('email', 'admin@example.com')->sole();
    $admin->forceFill(['email' => 'updated@example.com'])->save();
    $member = User::forceCreate(['name' => 'Asha', 'email' => 'asha@example.com', 'password' => Hash::make('password')]);
    $admin->organizations()->where('slug', 'south')->update(['user_id' => $member->id]);

    expect(fn () => $this->seed(AdminSeeder::class))->toThrow(RuntimeException::class, 'before seeding admin@example.com');
    $this->assertDatabaseCount('users', 3);
    $this->assertDatabaseHas('organizations', ['slug' => 'south', 'user_id' => $member->id]);
    expect($member->refresh()->is_admin)->toBeFalse();
});

it('rejects an unrelated administrator with a different password without overwriting it', function (): void {
    User::forceCreate([
        'name' => 'Other Admin',
        'email' => 'admin@example.com',
        'email_verified_at' => now(),
        'password' => Hash::make('changed password'),
        'is_admin' => true,
    ]);

    expect(fn () => $this->seed(AdminSeeder::class))->toThrow(RuntimeException::class, 'before seeding admin@example.com');
    $this->post('/admin/login', ['email' => 'admin@example.com', 'password' => 'changed password']);
    $this->assertAuthenticatedAs(User::sole());
});

it('returns to the originating panel after registration and signed verification', function (): void {
    Event::fake([Verified::class]);
    $this->get('/account/dashboard?project=harbour')->assertRedirect('/account/login');
    $this->post('/account/register', $this->registration)->assertRedirect('/account/email-verification/prompt');
    $user = User::sole();
    $this->assertAuthenticatedAs($user);
    Notification::assertCount(1);
    expect($this->get('/account/email-verification/prompt')->assertOk()->viewData('page')['encryptHistory'])->toBeTrue();
    $this->postJson('/account/dashboard')->assertForbidden();
    $this->postJson('/account/email-verification/prompt', ['component' => 'resend', 'method' => 'action'])->assertOk();
    Notification::assertSentToTimes($user, VerifyEmail::class, 2);
    $link = Notification::sent($user, VerifyEmail::class)->first()->toMail($user)->actionUrl;
    $this->get($link . '&extra=1')->assertForbidden();
    $this->get($link)->assertRedirect('/account/dashboard?project=harbour');
    expect($this->get('/account/dashboard')->assertOk()->viewData('page')['encryptHistory'])->toBeTrue();
    $this->get('/admin/dashboard')->assertForbidden();
    $this->postJson('/admin/projects')->assertForbidden();
    Event::assertDispatchedTimes(Verified::class, 1);
    $this->post('/account/logout')->assertRedirect('/account/login');
    $this->assertGuest();
    expect($this->get('/account/login')->assertOk()->viewData('page')['clearHistory'])->toBeTrue();
    $this->postJson('/account/dashboard')->assertUnauthorized();
});

it('sends optional verification links and checks the requirement on each request', function (): void {
    Panel::make('projects')->login()->canAccessPanel(true)->registration()
        ->emailVerification(EmailVerificationPrompt::make()->heading('Check your inbox'), isRequired: false)->register();
    Panel::make('staff')->login()->canAccessPanel(true)->emailVerification()
        ->requiresEmailVerification(static fn (User $member, Request $request): bool => $member->name === 'Asha' && $request->is('staff/*'))->register();
    Route::getRoutes()->refreshNameLookups();

    $this->post('/projects/register', $this->registration)->assertRedirect('/projects');
    $user = User::sole();
    $this->get('/projects/dashboard')->assertOk();
    $this->get('/staff/dashboard')->assertRedirect('/staff/email-verification/prompt');
    $prompt = $this->get('/projects/email-verification/prompt')->assertOk()->viewData('page');
    expect(data_get($prompt, 'props.page.schema.0.schema.0.schema.0.props.heading'))->toBe('Check your inbox');
    $this->postJson('/projects/email-verification/prompt', ['component' => 'resend', 'method' => 'action'])->assertOk();
    Notification::assertSentToTimes($user, VerifyEmail::class, 2);
    $this->get(Notification::sent($user, VerifyEmail::class)->first()->toMail($user)->actionUrl)->assertRedirect('/projects');
    $this->get('/staff/dashboard')->assertOk();
    $this->post('/projects/email-verification/prompt')->assertRedirect('/projects');
    Notification::assertSentToTimes($user, VerifyEmail::class, 2);
});

it('uses the configured login form with the current panel’s admission check after route caching', function (): void {
    $user = User::forceCreate(['name' => 'Asha', 'email' => $this->credentials['email'], 'password' => Hash::make($this->credentials['password'])]);
    $login = Login::make()->form([
        TextInput::make('email')->email()->required(),
        TextInput::make('password')->password()->required(),
        TextInput::make('invitation')->required(),
    ]);
    Panel::make('staff')->login($login)->canAccessPanel(false)->register();
    Panel::make('projects')->login($login)->canAccessPanel(true)->register();

    $routes = Route::getRoutes();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }
    Route::setCompiledRoutes($routes->compile());

    $page = $this->get('/projects/login')->assertOk()->viewData('page');
    expect(data_get($page, 'props.page.schema.0.schema.0.schema.1.schema.2.props.name'))->toBe('invitation');
    $this->post('/projects/login', $this->credentials)->assertSessionHasErrors('invitation');
    $credentials = [...$this->credentials, 'invitation' => 'Harbour'];
    $this->post('/staff/login', $credentials)->assertSessionHasErrors('email');
    $this->assertGuest();
    $this->post('/projects/login', $credentials)->assertRedirect('/projects');
    $this->assertAuthenticatedAs($user);
});

it('validates the configured form and passes transformed fields to the default registration', function (): void {
    Schema::table('users', static fn (Blueprint $table) => $table->string('timezone'));
    Panel::make('projects')->login()->canAccessPanel(true)->registration(ProjectRegistration::class)->register();
    $this->post('/projects/register', [...$this->registration, 'password_confirmation' => 'different'])
        ->assertSessionHasErrors(['timezone', 'invitation', 'password' => 'Enter the same password twice.']);
    $this->assertDatabaseCount('users', 0);
    $this->post('/projects/register', [...$this->registration, 'invitation' => 'Harbour', 'timezone' => 'Europe/London', 'is_admin' => true])->assertRedirect('/projects');
    $user = User::sole();
    expect($user->name)->toBe('ASHA')
        ->and($user->getAttribute('timezone'))->toBe('Europe/London')
        ->and($user->is_admin)->toBeFalse()
        ->and(Hash::check($this->credentials['password'], $user->password))->toBeTrue();
});

it('writes the registration password to the column declared by the guard model', function (string $page): void {
    Schema::table('users', static fn (Blueprint $table) => $table->renameColumn('password', 'login_password'));
    config(['auth.providers.users.model' => Member::class]);
    Panel::make('members')->login()->canAccessPanel(true)->registration($page)->register();

    $this->post('/members/register', $this->registration)->assertRedirect('/members');

    $member = Member::sole();
    $this->assertAuthenticatedAs($member);
    expect(Hash::check($this->credentials['password'], $member->getAuthPassword()))->toBeTrue();
})->with([Register::class, MemberRegistration::class]);

it('does not save a different password from the one confirmed on the form', function (): void {
    Panel::make('projects')->login()->canAccessPanel(true)->registration(TransformedPasswordRegistration::class)->register();

    $this->postJson('/projects/register', $this->registration)->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->assertDatabaseCount('users', 0);
});

it('keeps the registration field rules when replacing the operation', function (string $page): void {
    Panel::make('projects')->login()->canAccessPanel(true)->registration($page)->register();
    User::forceCreate(['name' => 'Asha', 'email' => $this->credentials['email'], 'password' => Hash::make(Str::random(20))]);

    $this->postJson('/projects/register', [
        'name' => str_repeat('A', 256),
        'email' => $this->credentials['email'],
        'password' => 'short',
        'password_confirmation' => 'short',
    ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'email', 'password']);
    $this->postJson('/projects/register', [...$this->registration, 'email' => 'ben@example.com'])
        ->assertRedirect('/projects/register')->assertSessionHas('review', ['name', 'email', 'password']);
    $this->assertGuest();
})->with([ReviewRegistration::class, ReplacementRegistration::class]);

it('renders the configured sign-out item on verification and protected pages only', function (): void {
    Panel::make('projects')->login()->canAccessPanel(true)->registration()->emailVerification()
        ->userMenuItems(['logout' => static fn (Action $action): Action => $action->label('Leave projects')])
        ->register();
    Route::getRoutes()->refreshNameLookups();

    $login = $this->get('/projects/login')->assertOk()->viewData('page');
    expect($login['props']['panel'])->not->toHaveKey('userMenu');
    $this->postJson('/projects/register', $this->registration)->assertRedirect('/projects/email-verification/prompt');
    $prompt = $this->get('/projects/email-verification/prompt')->assertOk()->viewData('page');
    expect($prompt['props']['panel']['navigation'])->toBe([])
        ->and($prompt['props']['panel']['userMenu']['groups'][0][0]['props'])->toMatchArray([
            'label' => 'Leave projects',
            'postToUrl' => true,
            'url' => '/projects/logout',
        ]);

    $user = User::sole();
    $this->get(Notification::sent($user, VerifyEmail::class)->sole()->toMail($user)->actionUrl)->assertRedirect('/projects');
    $dashboard = $this->get('/projects/dashboard')->assertOk()->viewData('page');
    expect($dashboard['props']['panel']['userMenu'])->toEqual($prompt['props']['panel']['userMenu']);
});

it('lets the login page extend `authenticate()` and keep Laravel sign-in', function (): void {
    $user = User::forceCreate(['name' => 'Asha', 'email' => $this->credentials['email'], 'password' => Hash::make($this->credentials['password'])]);
    $checks = [];
    Panel::make('projects')->login(InvitedLogin::class)->canAccessPanel(static function () use (&$checks): bool {
        $checks[] = Auth::check();

        return true;
    })->register();

    $this->post('/projects/login', $this->credentials)->assertSessionHasErrors('invitation');
    $this->assertGuest();
    $this->postJson('/projects/login?component=other&method=show', [...$this->credentials, 'invitation' => 'harbour'])->assertRedirect('/projects');
    $this->assertAuthenticatedAs($user);
    expect($checks)->toBe([false, true]);
});

it('runs only the configured `submitUsing()` with validated fields from the rendered form', function (): void {
    Panel::make('projects')->login(ProjectLogin::class)->canAccessPanel(true)->register();
    $this->withHeader('X-Filament-Form', 'card.form');
    $this->postJson('/projects/login', ['code' => 'harbour'], ['X-Closed' => 'yes'])->assertNotFound();
    $this->postJson('/projects/login', ['code' => 'harbour'], ['X-Paused' => 'yes'])->assertForbidden();
    $this->post('/projects/login', ['code' => 'harbour'], ['X-Expired' => 'yes'])->assertSessionHasErrors('invitation')->assertSessionMissing('_old_input');
    $this->post('/projects/login', ['code' => 'no'])->assertSessionHasErrors('code')->assertSessionMissing('_old_input');
    expect(ProjectLogin::$submissions)->toBe([]);
    $this->postJson('/projects/login', ['code' => ' harbour ', 'extra' => 'ignored'])->assertRedirect('/projects/login')->assertSessionHasNoErrors();
    expect(ProjectLogin::$submissions)->toBe([['code' => ' HARBOUR ']]);
    $this->postJson('/projects/login', ['code' => 'expired'])->assertUnprocessable()
        ->assertJsonPath('errors.code', ['Expired code.', 'Request another code.']);
    $this->assertGuest();
});

it('keeps the reset request redirect without sending a second link or showing the built-in message', function (): void {
    User::forceCreate(['name' => 'Asha', 'email' => $this->credentials['email'], 'password' => Hash::make($this->credentials['password'])]);
    Panel::make('projects')->login()->canAccessPanel(true)->passwordReset(requestAction: ProjectRecovery::class)->register();

    $this->post('/projects/password-reset/request', $this->credentials)
        ->assertRedirect('/projects/password-reset/request')
        ->assertSessionHas('recovery', ['email' => $this->credentials['email']])
        ->assertSessionMissing('filament.notifications');
    Notification::assertNothingSent();
});

it('does not sign in when a replacement form has no submission handler', function (): void {
    User::forceCreate(['name' => 'Asha', 'email' => $this->credentials['email'], 'password' => Hash::make($this->credentials['password'])]);
    Panel::make('projects')->login(ReplacementLogin::class)->canAccessPanel(true)->register();

    $this->post('/projects/login', $this->credentials)->assertRedirect('/projects/login')->assertSessionHasNoErrors();
    $this->assertGuest();
});

it('rejects competing save handlers on a direct form', function (): void {
    expect(static fn () => Panel::make('projects')->login(PersistentLogin::class)->canAccessPanel(true)->register())
        ->toThrow(LogicException::class, 'submitUsing()');
});

it('returns a signed-out user to the verification link and then their original page', function (): void {
    $this->post('/account/register', $this->registration);
    $user = User::sole();
    $link = Notification::sent($user, VerifyEmail::class)->sole()->toMail($user)->actionUrl;
    $this->post('/account/logout');

    $this->get('/account/dashboard?project=harbour')->assertRedirect('/account/login');
    $this->get($link)->assertRedirect('/account/login');
    $this->post('/account/login', $this->credentials)->assertRedirect($link);
    $this->get($link)->assertRedirect('/account/dashboard?project=harbour');
    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
});

it('can check the host user without installing account routes', function (): void {
    Panel::make('projects')->canAccessPanel(static fn (User $user): bool => $user->name === 'Asha')->register();
    $this->get('/projects/login')->assertNotFound();
    $this->get('/projects/dashboard')->assertUnauthorized();
    $user = User::forceCreate(['name' => 'Asha', 'email' => $this->credentials['email'], 'password' => Hash::make($this->credentials['password'])]);
    $this->actingAs($user)->get('/projects/dashboard')->assertOk();
    $user->name = 'Ben';
    $this->postJson('/projects/dashboard')->assertForbidden();
});

it('verifies the application session without installing panel login or logout routes', function (): void {
    Panel::make('projects')->canAccessPanel(true)->emailVerification()->register();
    Route::getRoutes()->refreshNameLookups();
    $user = User::forceCreate(['name' => 'Asha', 'email' => $this->credentials['email'], 'password' => Hash::make($this->credentials['password'])]);
    Auth::login($user);

    $this->get('/projects/login')->assertNotFound();
    $this->post('/projects/logout')->assertNotFound();
    $this->get('/projects/dashboard?project=harbour')->assertRedirect('/projects/email-verification/prompt');
    $this->postJson('/projects/dashboard')->assertForbidden();
    $prompt = $this->get('/projects/email-verification/prompt')->assertOk()->viewData('page');
    expect($prompt['props']['panel']['userMenu']['groups'])->toBe([]);
    $this->postJson($prompt['props']['page']['methodsUrl'], ['component' => 'resend', 'method' => 'action'])->assertOk();

    $link = Notification::sent($user, VerifyEmail::class)->sole()->toMail($user)->actionUrl;
    $this->get($link . '&extra=1')->assertForbidden();
    expect($user->refresh()->hasVerifiedEmail())->toBeFalse();
    $this->get($link)->assertRedirect('/projects/dashboard?project=harbour');
    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
    $this->get('/projects/dashboard')->assertOk();
});

it('requires the admitted application user on the prompt, resend and signed verification routes', function (): void {
    Panel::make('projects')->canAccessPanel(static fn (User $user): bool => $user->name === 'Asha')->emailVerification()->register();
    Route::getRoutes()->refreshNameLookups();
    $user = User::forceCreate(['name' => 'Ben', 'email' => 'ben@example.com', 'password' => Hash::make(Str::random(20))]);
    $link = app(VerifyEmail::class, ['panel' => 'projects'])->toMail($user)->actionUrl;
    $prompt = '/projects/email-verification/prompt';
    $resend = ['component' => 'resend', 'method' => 'action'];

    $this->get('/projects/dashboard')->assertUnauthorized();
    $this->get($prompt)->assertUnauthorized();
    $this->postJson($prompt, $resend)->assertUnauthorized();
    $this->get($link)->assertUnauthorized();

    $this->actingAs($user)->get($prompt)->assertForbidden();
    $this->postJson($prompt, $resend)->assertForbidden();
    $this->get($link)->assertForbidden();
    Notification::assertNothingSent();

    $other = User::forceCreate(['name' => 'Asha', 'email' => $this->credentials['email'], 'password' => Hash::make($this->credentials['password'])]);
    $this->actingAs($other)->get($link)->assertForbidden();
    expect($user->refresh()->hasVerifiedEmail())->toBeFalse()
        ->and($other->refresh()->hasVerifiedEmail())->toBeFalse();
});

it('throttles verification resends without a panel login page', function (): void {
    Panel::make('projects')->canAccessPanel(true)->emailVerification()->register();
    $user = User::forceCreate(['name' => 'Asha', 'email' => $this->credentials['email'], 'password' => Hash::make($this->credentials['password'])]);
    $this->actingAs($user);
    $resend = ['component' => 'resend', 'method' => 'action'];

    foreach (range(1, 6) as $attempt) {
        $this->postJson('/projects/email-verification/prompt', $resend)->assertOk();
    }

    $this->postJson('/projects/email-verification/prompt', $resend)->assertTooManyRequests();
    Notification::assertSentToTimes($user, VerifyEmail::class, 6);
});

it('checks access before creating a session and on each subsequent request', function (): void {
    $user = User::forceCreate(['name' => 'Asha', 'email' => $this->credentials['email'], 'password' => Hash::make($this->credentials['password'])]);
    Panel::make('staff')->login()->canAccessPanel(false)->register();
    Panel::make('projects')->path('work')->login()->canAccessPanel(static fn (User $user): bool => $user->name === 'Asha')->register();

    $this->get('/work/dashboard?project=harbour')->assertRedirect('/work/login');
    $this->get('/staff/dashboard')->assertRedirect('/staff/login');
    $this->post('/staff/login', $this->credentials)->assertSessionHasErrors('email');
    $this->assertGuest();
    $this->post('/work/login', [...$this->credentials, 'remember' => true])
        ->assertRedirect('/work/dashboard?project=harbour')->assertCookie(Auth::guard()->getRecallerName());
    $this->assertAuthenticatedAs($user);
    $this->get('/staff/dashboard')->assertForbidden();
    $this->get('/work/dashboard')->assertOk();

    $user->forceFill(['name' => 'Ben'])->save();
    Auth::forgetGuards();
    $this->get('/work/dashboard')->assertForbidden();
    $this->postJson('/work/dashboard', [])->assertForbidden();
    $this->postJson('/work/dashboard', [], ['X-Filament-Upload' => 'upload'])->assertForbidden();
});

it('distinguishes the authenticated user from the user being edited', function (bool $panelLogin): void {
    $editor = User::forceCreate(['name' => 'Asha', 'email' => $this->credentials['email'], 'password' => Hash::make($this->credentials['password'])]);
    $reader = User::forceCreate(['name' => 'Ben', 'email' => 'ben@example.com', 'password' => Hash::make(Str::random(20))]);
    $person = User::forceCreate(['name' => 'Casey', 'email' => 'casey@example.com', 'password' => Hash::make(Str::random(20))]);
    Gate::define('edit-person', static fn (User $actor, User $subject): bool => $actor->is($editor) && $subject->is($person));

    $panel = Panel::make('staff');

    if ($panelLogin) {
        $panel->login()->canAccessPanel(true);
    } else {
        $panel->middleware(['auth']);
    }

    $panel->pages([Page::make('people')->content([
        Form::make('person')
            ->subject(static fn (): User => $person->fresh())
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (Operation $operation, #[CurrentUser] User $actor, User $subject): bool => match ($operation) {
                Operation::Read => $actor->isNot($subject),
                Operation::Update => $actor->can('edit-person', $subject),
                default => false,
            }))
            ->schema([
                TextInput::make('name'),
                Action::make('inspect')->authorize('edit-person')->action(static fn (#[CurrentUser] User $actor, User $subject): array => [$actor->id, $subject->id]),
            ]),
    ])])->register();

    $action = ['component' => 'person.inspect', 'method' => 'action', 'state' => ['name' => 'Casey']];
    $baseline = fn () => data_get($this->get('/staff/people')->assertOk()->viewData('page'), 'props.page.schema.0.props.editBaseline');
    $submit = fn (string $name, ?string $editBaseline = null) => $this->postJson('/staff/people', [
        'component' => 'person', 'method' => 'submit', 'state' => ['name' => $name], 'editBaseline' => $editBaseline,
    ]);
    $submit('Guest')->assertUnauthorized();

    if ($panelLogin) {
        $this->post('/staff/login', $this->credentials)->assertRedirect();
    } else {
        $this->actingAs($editor);
    }

    $this->postJson('/staff/people', $action)->assertOk()->assertJsonPath('result', [$editor->id, $person->id]);
    $submit('Sky', $baseline())->assertOk()->assertJsonPath('submitted.state.name', 'Sky');
    expect($person->fresh()->name)->toBe('Sky')->and($editor->fresh()->name)->toBe('Asha');

    $this->actingAs($reader);
    $this->postJson('/staff/people', $action)->assertNotFound();
    $submit('Denied', $baseline())->assertForbidden();
    expect($person->fresh()->name)->toBe('Sky');
})->with(['panel login' => true, 'application middleware' => false]);

it('uses the application password broker and checks panel access again on reset', function (): void {
    Panel::make('staff')->login()->passwordReset()->canAccessPanel(false)->register();
    $this->post('/account/register', $this->registration);
    $user = User::sole();
    $this->post('/account/logout');
    $this->post('/staff/password-reset/request', ['email' => $user->email])->assertRedirect('/staff/password-reset/request');
    // A denied account sees the same popup as anyone else on the guest page.
    expect(Arr::except($this->get('/staff/password-reset/request')->viewData('page')['flash']['filamentNotifications'][0], 'id'))->toBe([
        'title' => 'We have emailed your password reset link.',
        'body' => "If your account doesn't exist, you will not receive the email.",
        'status' => 'success',
    ]);
    $this->assertDatabaseCount('password_reset_tokens', 0);
    Notification::assertNotSentTo($user, ResetPassword::class);
    $this->post('/account/password-reset/request', ['email' => $user->email])->assertRedirect('/account/password-reset/request');
    $notification = Notification::sent($user, ResetPassword::class)->sole();
    $link = $notification->toMail($user)->actionUrl;
    expect(parse_url($link, PHP_URL_PATH))->toBe('/account/password-reset/reset');
    $this->get($link)->assertOk();

    $password = Str::random(24);
    $data = ['email' => $user->email, 'token' => $notification->token, 'password' => $password, 'password_confirmation' => $password];
    $this->postJson($link, array_diff_key($data, ['token' => true]))
        ->assertUnprocessable()->assertJsonValidationErrors('token');
    $this->postJson('/account/password-reset/reset', [...$data, 'password_confirmation' => 'different'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->postJson('/account/password-reset/reset', [...$data, 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->post('/staff/password-reset/reset', $data)->assertForbidden();
    $this->post('/account/password-reset/reset', $data)->assertRedirect('/account/login');
    expect(Arr::except($this->get('/account/login')->viewData('page')['flash']['filamentNotifications'][0], 'id'))
        ->toBe(['title' => 'Your password has been reset.', 'status' => 'success']);
    expect(Hash::check($password, $user->refresh()->password))->toBeTrue();
    $this->post('/account/password-reset/reset', $data)->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('reports a validation error if another registration claims the email after validation', function (): void {
    DB::connection()->beforeStartingTransaction(function (): void {
        if (DB::transactionLevel() === 0) {
            User::forceCreate(['name' => 'First', 'email' => $this->credentials['email'], 'password' => Hash::make(Str::random(20))]);
        }
    });

    $this->post('/account/register', $this->registration)->assertSessionHasErrors('email')->assertSessionMissing('_old_input');
    expect(User::sole()->name)->toBe('First');
    $this->assertGuest();
    Notification::assertNothingSent();
});

it('does not sign in or notify a user when the model cancels registration', function (): void {
    User::creating(static fn (): bool => false);

    $this->post('/account/register', $this->registration)->assertForbidden();
    $this->assertDatabaseCount('users', 0);
    $this->assertGuest();
    Notification::assertNothingSent();
});

it('waits for the outer transaction to commit before completing registration', function (): void {
    Panel::make('members')->login()->canAccessPanel(true)->registration()->emailVerification()
        ->middleware([RegistrationTransaction::class])->register();
    Route::getRoutes()->refreshNameLookups();

    $response = $this->post('/members/register', $this->registration)->assertRedirect('/members/register');
    Notification::assertSentTo(User::sole(), VerifyEmail::class);

    $cookie = config('session.cookie');
    Auth::forgetGuards();
    session()->flush();
    $this->withCookie($cookie, $response->getCookie($cookie)->getValue())
        ->get('/members/register')->assertRedirect('/members/email-verification/prompt');
    $this->assertAuthenticatedAs(User::sole());
});

it('does not return field errors for an account that was already created', function (bool $withTransaction): void {
    Panel::make('members')->login()->canAccessPanel(true)->registration()
        ->middleware($withTransaction ? [RegistrationTransaction::class] : [])->register();
    Event::listen(Registered::class, static fn (): never => throw ValidationException::withMessages(['email' => 'Too late.']));

    $this->postJson('/members/register', $this->registration)->assertServerError();
    $this->assertDatabaseCount('users', 1);
    $this->assertGuest();
    Notification::assertNothingSent();
})->with([false, true]);

it('checks registration against database defaults and rolls back a denied account', function (): void {
    Schema::table('users', static fn (Blueprint $table) => $table->string('role')->default('member'));
    Panel::make('staff')->login()->canAccessPanel(static fn (User $user): bool => $user->getAttribute('role') === 'staff')->registration()->register();
    Panel::make('members')->login()->canAccessPanel(static fn (User $user): bool => $user->getAttribute('role') === 'member')->registration()->register();
    $this->post('/staff/register', $this->registration)->assertForbidden();
    $this->assertDatabaseCount('users', 0);
    $this->assertGuest();
    Notification::assertNothingSent();

    $this->post('/members/register', $this->registration)->assertRedirect('/members');
    $this->assertAuthenticatedAs(User::sole());
});

class RegistrationTransaction
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (! $request->isMethod('POST')) {
            return $next($request);
        }

        return DB::transaction(static function () use ($request, $next): mixed {
            $response = $next($request);
            expect(Auth::guest())->toBeTrue();
            Notification::assertNothingSent();

            return $response;
        });
    }
}

class Member extends User
{
    protected $table = 'users';

    protected $authPasswordName = 'login_password';
}

class MemberRegistration extends Register
{
    protected function getPasswordFormComponent(): TextInput
    {
        return TextInput::make('password')->password()->required()->confirmed()->attribute('login_password');
    }
}

class ProjectRegistration extends Register
{
    public function configureForm(FilamentSchema $schema): FilamentSchema
    {
        return $schema->components([
            $this->getNameFormComponent()->submitUsing(static fn (string $state): string => strtoupper($state)),
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent()->validationMessages(['confirmed' => 'Enter the same password twice.']),
            $this->getPasswordConfirmationFormComponent(),
            TextInput::make('timezone')->required(),
            TextInput::make('invitation')->required()->submitted(false),
        ]);
    }
}

class TransformedPasswordRegistration extends Register
{
    protected function getPasswordFormComponent(): TextInput
    {
        return parent::getPasswordFormComponent()->submitUsing(static fn (string $state): string => Hash::make($state));
    }
}

class ReviewRegistration extends Register
{
    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()->persistence(null)->submitUsing($this->review(...));
    }

    /** @param array<string, mixed> $data */
    protected function review(array $data): void
    {
        session()->flash('review', array_keys($data));
    }
}

class ReplacementRegistration extends ReviewRegistration
{
    public function getFormContentComponent(): Form
    {
        return Form::make('form')->submitDirectly()->schema($this->getForm())->submitUsing($this->review(...));
    }
}

class InvitedLogin extends Login
{
    public function configureForm(FilamentSchema $schema): FilamentSchema
    {
        return $schema->components([
            ...$schema->getComponents(),
            TextInput::make('invitation')->submitUsing(static fn (?string $state): string => strtoupper($state ?? '')),
        ]);
    }

    public function authenticate(array $data): void
    {
        if (($data['invitation'] ?? null) !== 'HARBOUR') {
            throw ValidationException::withMessages(['invitation' => 'Invalid invitation.']);
        }

        parent::authenticate($data);
    }
}

class ProjectLogin extends Login
{
    /** @var list<array<string, mixed>> */
    public static array $submissions = [];

    public function configureContent(FilamentSchema $schema): FilamentSchema
    {
        return $schema->components([
            Section::make()->key('card')
                ->hidden(static fn (Request $request): bool => $request->hasHeader('X-Closed'))
                ->disabled(static function (Request $request): bool {
                    if ($request->hasHeader('X-Expired')) {
                        throw ValidationException::withMessages(['invitation' => 'Invitation expired.']);
                    }

                    return $request->hasHeader('X-Paused');
                })
                ->schema([
                    $this->getFormContentComponent()->schema([
                        TextInput::make('code')->password()->required()->minLength(5)->submitUsing(static fn (string $state): string => strtoupper($state)),
                    ])->submitUsing(static function (array $data): void {
                        if ($data['code'] === 'EXPIRED') {
                            throw ValidationException::withMessages(['code' => ['Expired code.', 'Request another code.']]);
                        }

                        self::$submissions[] = $data;
                    }),
                ]),
        ]);
    }
}

class ProjectRecovery extends RequestPasswordReset
{
    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()->submitUsing(static function (array $data): void {
            session()->flash('recovery', $data);
        });
    }
}

class ReplacementLogin extends Login
{
    public function getFormContentComponent(): Form
    {
        return Form::make('form')->submitDirectly()->schema($this->getForm());
    }
}

class PersistentLogin extends Login
{
    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()
            ->subject(User::class)
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true));
    }
}

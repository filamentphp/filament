<?php

use App\Models\User;
use Filament\Actions\Action;
use Filament\Auth\Notifications\ResetPassword;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Illuminate\Auth\Events\Verified;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    Notification::fake();
    $password = Str::random(20);
    $this->credentials = ['email' => 'asha@example.com', 'password' => $password];
    $this->registration = [...$this->credentials, 'password_confirmation' => $password, 'name' => 'Asha'];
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
    $this->post('/account/email-verification/prompt')->assertRedirect('/account/email-verification/prompt');
    Notification::assertSentToTimes($user, VerifyEmail::class, 2);
    $link = Notification::sent($user, VerifyEmail::class)->first()->toMail($user)->actionUrl;
    $this->get($link . '&extra=1')->assertForbidden();
    $this->get($link)->assertRedirect('/account/dashboard?project=harbour');
    expect($this->get('/account/dashboard')->assertOk()->viewData('page')['encryptHistory'])->toBeTrue();
    Event::assertDispatchedTimes(Verified::class, 1);
    $this->post('/account/logout')->assertRedirect('/account/login');
    $this->assertGuest();
    expect($this->get('/account/login')->assertOk()->viewData('page')['clearHistory'])->toBeTrue();
    $this->postJson('/account/dashboard')->assertUnauthorized();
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
    $submit = fn (string $name) => $this->postJson('/staff/people', ['component' => 'person', 'method' => 'submit', 'state' => ['name' => $name]]);
    $submit('Guest')->assertUnauthorized();

    if ($panelLogin) {
        $this->post('/staff/login', $this->credentials)->assertRedirect();
    } else {
        $this->actingAs($editor);
    }

    $this->postJson('/staff/people', $action)->assertOk()->assertJsonPath('result', [$editor->id, $person->id]);
    $submit('Sky')->assertOk();
    expect($person->fresh()->name)->toBe('Sky')->and($editor->fresh()->name)->toBe('Asha');

    $this->actingAs($reader);
    $this->get('/staff/people')->assertOk();
    $this->postJson('/staff/people', $action)->assertNotFound();
    $submit('Denied')->assertForbidden();
    expect($person->fresh()->name)->toBe('Sky');
})->with(['panel login' => true, 'application middleware' => false]);

it('uses the application password broker and checks panel access again on reset', function (): void {
    Panel::make('staff')->login()->passwordReset()->canAccessPanel(false)->register();
    $this->post('/account/register', $this->registration);
    $user = User::sole();
    $this->post('/account/logout');
    $this->post('/staff/password-reset/request', ['email' => $user->email])->assertRedirect('/staff/password-reset/request');
    $this->assertDatabaseCount('password_reset_tokens', 0);
    Notification::assertNotSentTo($user, ResetPassword::class);
    $this->post('/account/password-reset/request', ['email' => $user->email])->assertRedirect('/account/password-reset/request');
    $notification = Notification::sent($user, ResetPassword::class)->sole();
    $link = $notification->toMail($user)->actionUrl;
    expect(parse_url($link, PHP_URL_PATH))->toBe('/account/password-reset/reset');
    $this->get($link)->assertOk();

    $password = Str::random(24);
    $data = ['email' => $user->email, 'token' => $notification->token, 'password' => $password, 'password_confirmation' => $password];
    $this->post('/staff/password-reset/reset', $data)->assertForbidden();
    $this->post('/account/password-reset/reset', $data)->assertRedirect('/account/login');
    expect(Hash::check($password, $user->refresh()->password))->toBeTrue();
    $this->post('/account/password-reset/reset', $data)->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('reports a validation error if another registration claims the email after validation', function (): void {
    DB::connection()->beforeStartingTransaction(function (): void {
        User::forceCreate(['name' => 'First', 'email' => $this->credentials['email'], 'password' => Hash::make(Str::random(20))]);
    });

    $this->post('/account/register', $this->registration)->assertSessionHasErrors('email');
    expect(User::sole()->name)->toBe('First');
    $this->assertGuest();
    Notification::assertNothingSent();
});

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

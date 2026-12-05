<?php

use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Contracts\HasLoginWindowVersion;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Auth\MultiFactor\MultiFactorLoginWindow;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Panel;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('filament:assets');
    Notification::fake();
    Filament::setCurrentPanel('app-authentication');
});

it('challenges each fresh login when the interval is not configured', function (): void {
    $user = User::factory()->hasAppAuthentication()->create();
    $provider = app(AppAuthentication::class);

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect()
        ->fillForm([$provider->getId() => ['code' => $provider->getCurrentCode($user)]], 'multiFactorChallengeForm')
        ->call('authenticate')->assertRedirect(Filament::getUrl());

    Auth::logout();
    session()->invalidate();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect();
    $this->assertGuest();
});

it('requires an initial challenge and rolls the account window through its inclusive boundary', function (): void {
    $this->travelTo(now()->startOfSecond());

    $user = User::factory()->hasAppAuthentication()->create();
    $provider = app(AppAuthentication::class);
    Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationRechallengeInterval(3600);

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect()
        ->fillForm([$provider->getId() => ['code' => $provider->getCurrentCode($user)]], 'multiFactorChallengeForm')
        ->call('authenticate')->assertRedirect(Filament::getUrl());

    foreach ([3599, 3600] as $elapsed) {
        Auth::logout();
        session()->invalidate();
        $this->travel($elapsed)->seconds();

        livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
            ->call('authenticate')->assertRedirect(Filament::getUrl());
        $this->assertAuthenticatedAs($user);
    }

    $this->travel(3601)->seconds();
    $this->assertAuthenticatedAs($user);

    Auth::logout();
    session()->invalidate();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect();
    $this->assertGuest();
});

it('does not extend a window after an invalid password or establish one from an abandoned or failed challenge', function (): void {
    $user = User::factory()->hasAppAuthentication()->create();
    $provider = app(AppAuthentication::class);
    $panel = Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationRechallengeInterval(3600);
    $window = app(MultiFactorLoginWindow::class);
    $snapshot = $window->snapshot($panel, $user);

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect()
        ->fillForm([$provider->getId() => ['code' => $provider->getCurrentCode($user) === '000000' ? '111111' : '000000']], 'multiFactorChallengeForm')
        ->call('authenticate')->assertHasErrors();

    expect($window->permitsLogin($panel, $user, $snapshot))->toBeFalse();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect()
        ->fillForm([$provider->getId() => ['code' => $provider->getCurrentCode($user)]], 'multiFactorChallengeForm')
        ->call('authenticate')->assertRedirect(Filament::getUrl());

    Auth::logout();
    session()->invalidate();
    $this->travel(3599)->seconds();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'wrong-password'])
        ->call('authenticate')->assertHasErrors(['data.email']);

    $this->travel(2)->seconds();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect();
    $this->assertGuest();
});

it('allows an email challenge to establish the window and invalidates it when the recipient changes', function (): void {
    Filament::setCurrentPanel('email-authentication');
    $provider = EmailAuthentication::make()->generateCodesUsing(fn (): string => '123456');
    Filament::getCurrentOrDefaultPanel()
        ->multiFactorAuthentication($provider)
        ->multiFactorAuthenticationRechallengeInterval(3600);
    $user = User::factory()->hasEmailAuthentication()->create();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect()
        ->fillForm([$provider->getId() => ['code' => '123456']], 'multiFactorChallengeForm')
        ->call('authenticate')->assertRedirect(Filament::getUrl());

    Auth::logout();
    session()->invalidate();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertRedirect(Filament::getUrl());

    Auth::logout();
    $user->update(['email' => 'new-recipient@example.test']);

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect();
    $this->assertGuest();
});

it('can establish the window with an accepted recovery code', function (): void {
    $provider = AppAuthentication::make()->recoverable();
    Filament::getCurrentOrDefaultPanel()
        ->multiFactorAuthentication($provider)
        ->multiFactorAuthenticationRechallengeInterval(3600);
    $codes = $provider->generateRecoveryCodes();
    $user = User::factory()->hasAppAuthentication($codes)->create();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect()
        ->callAction(TestAction::make('useRecoveryCode')->schemaComponent("{$provider->getId()}.code", schema: 'multiFactorChallengeForm'))
        ->fillForm([$provider->getId() => ['recoveryCode' => $codes[0]]], 'multiFactorChallengeForm')
        ->call('authenticate')->assertRedirect(Filament::getUrl());

    Auth::logout();
    session()->invalidate();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertRedirect(Filament::getUrl());
});

it('keeps required setup for users without a factor and requires a login challenge after enrollment', function (): void {
    Filament::setCurrentPanel('required-multi-factor-authentication');
    Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationRechallengeInterval(3600);
    $provider = app(AppAuthentication::class);
    $user = User::factory()->create();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertRedirect();
    $this->get(Filament::getUrl())->assertRedirect(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());

    Auth::logout();
    $provider->saveSecret($user, $provider->generateSecret());

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect();
    $this->assertGuest();
});

it('isolates account, panel, guard and policy versions and discards stale concurrent writes after revocation', function (): void {
    $this->travelTo(now()->startOfSecond());

    $user = User::factory()->hasAppAuthentication()->create();
    $otherUser = User::factory()->hasAppAuthentication()->create();
    $panel = Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationRechallengeInterval(60);
    $otherPanel = Panel::make()->id('other')->multiFactorAuthentication(AppAuthentication::make())->multiFactorAuthenticationRechallengeInterval(60);
    $otherGuard = clone $panel;
    $otherGuard->authGuard('other');
    $window = app(MultiFactorLoginWindow::class);
    $snapshot = $window->snapshot($panel, $user);
    $later = now()->toImmutable();

    $window->record($panel, $user, $snapshot, $later);
    $window->record($panel, $user, $snapshot, $later->subSeconds(50));
    $this->travel(60)->seconds();

    expect($window->permitsLogin($panel, $user, $snapshot))->toBeTrue()
        ->and($window->permitsLogin($panel, $otherUser, $snapshot))->toBeFalse()
        ->and($window->permitsLogin($otherPanel, $user, $snapshot))->toBeFalse()
        ->and($window->permitsLogin($otherGuard, $user, $snapshot))->toBeFalse();

    $this->travelTo($later->addSeconds(60)->addMicrosecond());
    expect($window->permitsLogin($panel, $user, $snapshot))->toBeFalse();

    $window->revoke($panel, $user);
    $window->record($panel, $user, $snapshot, $later->addSeconds(60));

    expect($window->permitsLogin($panel, $user, $snapshot))->toBeFalse();

    $revokedSnapshot = $window->snapshot($panel, $user);
    $window->record($panel, $user, $revokedSnapshot, $later->addSeconds(60));
    $panel->multiFactorAuthenticationRechallengeInterval(60, version: '2');

    expect($window->permitsLogin($panel, $user, $revokedSnapshot))->toBeFalse();
});

it('requires a fresh challenge when the password or enrolled app secret has changed', function (): void {
    $user = User::factory()->hasAppAuthentication()->create();
    $panel = Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationRechallengeInterval(60);
    $window = app(MultiFactorLoginWindow::class);
    $snapshot = $window->snapshot($panel, $user);
    $window->record($panel, $user, $snapshot, now());

    $user->update(['password' => Hash::make('new-password')]);
    expect($window->permitsLogin($panel, $user, $snapshot))->toBeFalse();

    $snapshot = $window->snapshot($panel, $user);
    $window->record($panel, $user, $snapshot, now());
    $provider = app(AppAuthentication::class);
    $provider->saveSecret($user, $provider->generateSecret());

    expect($window->permitsLogin($panel, $user, $snapshot))->toBeFalse();
});

it('lets custom providers opt in without changing the provider contract or the challenge form', function (): void {
    $provider = new class implements HasLoginWindowVersion, MultiFactorAuthenticationProvider
    {
        public function isEnabled(Authenticatable $user): bool
        {
            return true;
        }

        public function getId(): string
        {
            return 'custom';
        }

        public function getLoginFormLabel(): string
        {
            return 'Custom';
        }

        public function getManagementSchemaComponents(): array
        {
            return [];
        }

        public function getChallengeFormComponents(Authenticatable $user): array
        {
            return [TextInput::make('code')->required()->rule('in:123456')];
        }

        public function getLoginWindowVersion(Authenticatable $user): ?string
        {
            return 'custom-enrollment-1';
        }
    };

    Filament::getCurrentOrDefaultPanel()->multiFactorAuthentication($provider)->multiFactorAuthenticationRechallengeInterval(3600);
    $user = User::factory()->create();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect()
        ->fillForm(['custom' => ['code' => '123456']], 'multiFactorChallengeForm')
        ->call('authenticate')->assertRedirect(Filament::getUrl());

    Auth::logout();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertRedirect(Filament::getUrl());
});

it('does not extend a window when access to the panel is denied', function (): void {
    Filament::setCurrentPanel('inaccessible-multi-factor-authentication');
    $panel = Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationRechallengeInterval(60);
    $user = User::factory()->hasEmailAuthentication()->create();
    $window = app(MultiFactorLoginWindow::class);
    $snapshot = $window->snapshot($panel, $user);
    $window->record($panel, $user, $snapshot, now());

    $this->travel(59)->seconds();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertHasErrors(['data.email']);

    $this->assertGuest();
    $this->travel(2)->seconds();

    expect($window->permitsLogin($panel, $user, $snapshot))->toBeFalse();
});

it('does not extend a window during a rate-limited password login', function (): void {
    $panel = Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationRechallengeInterval(60);
    $user = User::factory()->hasAppAuthentication()->create();
    $window = app(MultiFactorLoginWindow::class);
    $snapshot = $window->snapshot($panel, $user);
    $window->record($panel, $user, $snapshot, now());

    $this->travel(59)->seconds();

    foreach (range(1, 5) as $attempt) {
        livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'wrong-password'])
            ->call('authenticate')->assertHasErrors(['data.email']);
    }

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect();

    $this->assertGuest();
    $this->travel(2)->seconds();

    expect($window->permitsLogin($panel, $user, $snapshot))->toBeFalse();
});

it('does not establish or extend a panel window through the guard outside Filament', function (): void {
    $panel = Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationRechallengeInterval(60);
    $user = User::factory()->hasAppAuthentication()->create();
    $window = app(MultiFactorLoginWindow::class);
    $snapshot = $window->snapshot($panel, $user);

    expect(Auth::attempt(['email' => $user->email, 'password' => 'password']))->toBeTrue()
        ->and($window->permitsLogin($panel, $user, $snapshot))->toBeFalse();

    Auth::logout();
    $window->record($panel, $user, $snapshot, now());
    $this->travel(59)->seconds();

    expect(Auth::attempt(['email' => $user->email, 'password' => 'password']))->toBeTrue();

    $this->travel(2)->seconds();

    expect($window->permitsLogin($panel, $user, $snapshot))->toBeFalse();
});

it('does not finish a pending challenge from before explicit revocation', function (): void {
    $panel = Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationRechallengeInterval(3600);
    $user = User::factory()->hasAppAuthentication()->create();
    $provider = app(AppAuthentication::class);
    $window = app(MultiFactorLoginWindow::class);

    $login = livewire(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect();

    $window->revoke($panel, $user);

    $login->fillForm([$provider->getId() => ['code' => $provider->getCurrentCode($user)]], 'multiFactorChallengeForm')
        ->call('authenticate')->assertHasErrors(['data.email']);
    $this->assertGuest();

    $snapshot = $window->snapshot($panel, $user);
    expect($window->permitsLogin($panel, $user, $snapshot))->toBeFalse();
});

it('falls back to a challenge when the cache store cannot persist trust with atomic locks', function (): void {
    config(['cache.stores.without-locks' => ['driver' => 'null'], 'cache.default' => 'without-locks']);
    $panel = Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationRechallengeInterval(3600);
    $user = User::factory()->hasAppAuthentication()->create();

    expect(app(MultiFactorLoginWindow::class)->snapshot($panel, $user))->toBeNull();

    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect();
    $this->assertGuest();
});

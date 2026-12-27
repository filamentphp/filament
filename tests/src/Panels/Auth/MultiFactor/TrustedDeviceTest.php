<?php

use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Auth\MultiFactor\TrustedDevice;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel('app-authentication');
    $this->travelTo(now()->startOfSecond());
});

it('requires a successful opted-in challenge before issuing a trusted-device cookie', function (): void {
    $panel = Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationTrustedDeviceDuration(60);
    $user = User::factory()->hasAppAuthentication()->create();
    $provider = app(AppAuthentication::class);
    $trustedDevice = app(TrustedDevice::class);
    $name = $trustedDevice->cookieName($panel, $user);

    $login = livewire(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')
        ->assertNoRedirect()
        ->assertFormFieldExists('trustDevice', 'multiFactorChallengeForm');

    expect(Cookie::queued($name))->toBeNull();
    $this->assertGuest();

    $login->fillForm([
        'trustDevice' => true,
        $provider->getId() => ['code' => $provider->getCurrentCode($user)],
    ], 'multiFactorChallengeForm')
        ->call('authenticate')
        ->assertRedirect(Filament::getUrl());

    $this->assertAuthenticatedAs($user);
    $cookie = Cookie::queued($name);
    expect($cookie)->not->toBeNull()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getPath())->toBe('/')
        ->and($cookie->getDomain())->toBeNull();

    Auth::logout();
    session()->invalidate();
    Cookie::unqueue($name, '/');
    Livewire::withCookie($name, $cookie->getValue());

    livewire(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')
        ->assertRedirect(Filament::getUrl());

    expect(Cookie::queued($name))->toBeNull();
    $this->assertAuthenticatedAs($user);
});

it('uses absolute expiry, denies missing or modified cookies, and isolates accounts and panels', function (): void {
    $panel = Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationTrustedDeviceDuration(60);
    $user = User::factory()->hasAppAuthentication()->create();
    $anotherUser = User::factory()->hasAppAuthentication()->create();
    $anotherPanel = Panel::make()->id('other')->multiFactorAuthentication(AppAuthentication::make())->multiFactorAuthenticationTrustedDeviceDuration(60);
    $trustedDevice = app(TrustedDevice::class);
    $name = $trustedDevice->cookieName($panel, $user);
    $snapshot = $trustedDevice->snapshot($panel, $user, initialize: true);

    expect($trustedDevice->permitsLogin($panel, $user))->toBeFalse();
    $trustedDevice->remember($panel, $user, $snapshot, now()->getTimestamp());

    $cookie = Cookie::queued($name);
    $token = $cookie->getValue();

    request()->cookies->set($name, str_repeat('a', 64));
    expect($trustedDevice->permitsLogin($panel, $user))->toBeFalse();

    request()->cookies->set($name, $token);
    expect($trustedDevice->permitsLogin($panel, $user))->toBeTrue()
        ->and($trustedDevice->permitsLogin($panel, $anotherUser))->toBeFalse()
        ->and($trustedDevice->permitsLogin($anotherPanel, $user))->toBeFalse();

    $this->travel(59)->seconds();
    expect($trustedDevice->permitsLogin($panel, $user))->toBeTrue();

    $this->travel(1)->seconds();
    expect($trustedDevice->permitsLogin($panel, $user))->toBeFalse();
});

it('invalidates trusted devices after password or factor changes and explicit revocation', function (): void {
    $panel = Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationTrustedDeviceDuration(60);
    $user = User::factory()->hasAppAuthentication()->create();
    $trustedDevice = app(TrustedDevice::class);
    $name = $trustedDevice->cookieName($panel, $user);

    $remember = function () use ($trustedDevice, $panel, $user, $name): void {
        $trustedDevice->remember($panel, $user, $trustedDevice->snapshot($panel, $user, initialize: true), now()->getTimestamp());
        request()->cookies->set($name, Cookie::queued($name)->getValue());
        expect($trustedDevice->permitsLogin($panel, $user))->toBeTrue();
    };

    $remember();
    $user->update(['password' => Hash::make('new-password')]);
    expect($trustedDevice->permitsLogin($panel, $user))->toBeFalse();

    $remember();
    $provider = app(AppAuthentication::class);
    $provider->saveSecret($user, $provider->generateSecret());
    expect($trustedDevice->permitsLogin($panel, $user))->toBeFalse();

    $remember();
    $trustedDevice->revokeForUser($user);
    expect($trustedDevice->permitsLogin($panel, $user))->toBeFalse();
});

it('requires MFA even with a previously valid cookie if the feature is turned off', function (): void {
    $panel = Filament::getCurrentOrDefaultPanel()->multiFactorAuthenticationTrustedDeviceDuration(60);
    $user = User::factory()->hasAppAuthentication()->create();
    $trustedDevice = app(TrustedDevice::class);
    $name = $trustedDevice->cookieName($panel, $user);
    $trustedDevice->remember($panel, $user, $trustedDevice->snapshot($panel, $user, initialize: true), now()->getTimestamp());
    request()->cookies->set($name, Cookie::queued($name)->getValue());

    $panel->multiFactorAuthenticationTrustedDeviceDuration(null);
    expect($trustedDevice->permitsLogin($panel, $user))->toBeFalse();

    livewire(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')
        ->assertNoRedirect()
        ->assertFormFieldDoesNotExist('trustDevice', 'multiFactorChallengeForm');
    $this->assertGuest();
});

it('allows an opted-in email challenge to grant browser trust', function (): void {
    Notification::fake();
    Filament::setCurrentPanel('email-authentication');
    $panel = Filament::getCurrentOrDefaultPanel()
        ->multiFactorAuthentication(EmailAuthentication::make()->generateCodesUsing(fn (): string => '123456'))
        ->multiFactorAuthenticationTrustedDeviceDuration(60);
    $user = User::factory()->hasEmailAuthentication()->create();

    livewire(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect()
        ->fillForm(['trustDevice' => true, 'email_code' => ['code' => '123456']], 'multiFactorChallengeForm')
        ->call('authenticate')->assertRedirect(Filament::getUrl());

    expect(Cookie::queued(app(TrustedDevice::class)->cookieName($panel, $user)))->not->toBeNull();
});

it('does not grant trust when the challenge fails or the checkbox is left unchecked', function (): void {
    Notification::fake();
    Filament::setCurrentPanel('email-authentication');
    $panel = Filament::getCurrentOrDefaultPanel()
        ->multiFactorAuthentication(EmailAuthentication::make()->generateCodesUsing(fn (): string => '123456'))
        ->multiFactorAuthenticationTrustedDeviceDuration(60);
    $user = User::factory()->hasEmailAuthentication()->create();
    $name = app(TrustedDevice::class)->cookieName($panel, $user);

    $login = livewire(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect();

    $login->fillForm(['trustDevice' => true, 'email_code' => ['code' => '000000']], 'multiFactorChallengeForm')
        ->call('authenticate')->assertNoRedirect()->assertHasFormErrors();

    $this->assertGuest();
    expect(Cookie::queued($name))->toBeNull();

    $login->fillForm(['trustDevice' => false, 'email_code' => ['code' => '123456']], 'multiFactorChallengeForm')
        ->call('authenticate')->assertRedirect(Filament::getUrl());

    $this->assertAuthenticatedAs($user);
    expect(Cookie::queued($name))->toBeNull();
});

it('does not allow an outstanding challenge to grant trust after devices are revoked', function (): void {
    Notification::fake();
    Filament::setCurrentPanel('email-authentication');
    $panel = Filament::getCurrentOrDefaultPanel()
        ->multiFactorAuthentication(EmailAuthentication::make()->generateCodesUsing(fn (): string => '123456'))
        ->multiFactorAuthenticationTrustedDeviceDuration(60);
    $user = User::factory()->hasEmailAuthentication()->create();
    $trustedDevice = app(TrustedDevice::class);

    $login = livewire(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertNoRedirect();

    $trustedDevice->revokeForUser($user);

    $login->fillForm(['trustDevice' => true, 'email_code' => ['code' => '123456']], 'multiFactorChallengeForm')
        ->call('authenticate')->assertRedirect(Filament::getUrl());

    $this->assertAuthenticatedAs($user);
    expect(Cookie::queued($trustedDevice->cookieName($panel, $user)))->toBeNull();
});

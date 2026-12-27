<?php

use Filament\Auth\MultiFactor\Email\Notifications\VerifyEmailAuthentication;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Auth\Events\Failed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('filament:assets');
});

describe('routing', function (): void {
    it('can render the login page', function (): void {
        expect(Filament::getLoginUrl())->toEndWith('/login');

        $this->get(Filament::getLoginUrl())
            ->assertSuccessful();
    });

    it('can render page with a custom slug', function (): void {
        Filament::setCurrentPanel('slugs');

        expect(Filament::getLoginUrl())->toEndWith('/login-test');

        $this->get(Filament::getLoginUrl())
            ->assertSuccessful();
    });

});

describe('authentication', function (): void {
    it('can authenticate', function (): void {
        $this->assertGuest();

        $userToAuthenticate = User::factory()->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertRedirect(Filament::getUrl());

        $this->assertAuthenticatedAs($userToAuthenticate);
    });

    it('rotates the session ID after a successful authentication to prevent session fixation', function (): void {
        $userToAuthenticate = User::factory()->create();

        $sessionIdBefore = session()->getId();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertRedirect(Filament::getUrl());

        expect(session()->getId())->not->toBe($sessionIdBefore);
    });

    it('rotates the CSRF token after a successful authentication', function (): void {
        $userToAuthenticate = User::factory()->create();

        session()->start();
        $csrfTokenBefore = session()->token();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertRedirect(Filament::getUrl());

        expect(session()->token())->not->toBe($csrfTokenBefore);
    });

    it('does not rotate the CSRF token when authentication fails (control)', function (): void {
        $userToAuthenticate = User::factory()->create();

        session()->start();
        $csrfTokenBefore = session()->token();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'wrong-password',
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        expect(session()->token())->toBe($csrfTokenBefore);
    });

    it('can authenticate and redirect user to their intended URL', function (): void {
        session()->put('url.intended', $intendedUrl = Str::random());

        $userToAuthenticate = User::factory()->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertRedirect($intendedUrl);
    });

    it('can redirect unauthenticated app requests', function (): void {
        $this->get(route('filament.admin.pages.dashboard'))->assertRedirect(Filament::getLoginUrl());
    });

    it('does not pad a successful authentication when the panel registers no multi-factor authentication providers', function (): void {
        expect(Filament::getMultiFactorAuthenticationProviders())->toBe([]);

        $userToAuthenticate = User::factory()->create();

        $padding = [];

        Sleep::fake();
        Sleep::whenFakingSleep(function ($duration) use (&$padding): void {
            $padding[] = $duration->totalMilliseconds;
        });

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertRedirect(Filament::getUrl());

        expect($padding)->toBe([]);
    });

    it('still pads a successful authentication when the panel registers a multi-factor authentication provider (control)', function (): void {
        Filament::setCurrentPanel('app-authentication');

        // `Timebox` skips padding when a path already took longer than its duration, so
        // a duration that no runner can exceed keeps the padding independent of runner
        // speed. `Sleep` is faked, so the duration costs no real time.
        config()->set('auth.timebox_duration', 60_000_000);

        $userToAuthenticate = User::factory()->create();

        $padding = [];

        Sleep::fake();
        Sleep::whenFakingSleep(function ($duration) use (&$padding): void {
            $padding[] = $duration->totalMilliseconds;
        });

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        expect($padding)->not->toBe([]);
    });

});

describe('authentication failures', function (): void {
    it('cannot authenticate with incorrect credentials', function (): void {
        Event::fake([Failed::class]);

        $userToAuthenticate = User::factory()->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'incorrect-password',
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();

        Event::assertDispatched(function (Failed $event) use ($userToAuthenticate): bool {
            if ($event->guard !== 'web') {
                return false;
            }

            if (! $event->user->is($userToAuthenticate)) {
                return false;
            }

            return $event->credentials === [
                'email' => $userToAuthenticate->email,
                'password' => 'incorrect-password',
            ];
        });

        Event::assertDispatchedTimes(Failed::class, 1);
    });

    it('dispatches `Failed` once when credentials change before final validation without multi-factor authentication', function (): void {
        expect(Filament::getMultiFactorAuthenticationProviders())->toBe([]);

        $userToAuthenticate = User::factory()->create();

        $attemptingEvents = 0;
        $failedEvents = 0;

        Event::listen(Attempting::class, static function () use (&$attemptingEvents, $userToAuthenticate): void {
            $attemptingEvents++;

            if ($attemptingEvents !== 2) {
                return;
            }

            $userToAuthenticate->newQuery()
                ->whereKey($userToAuthenticate->getKey())
                ->update(['password' => Hash::make('new-password')]);
        });

        Event::listen(Failed::class, static function () use (&$failedEvents): void {
            $failedEvents++;
        });

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();

        $freshUser = $userToAuthenticate->fresh();

        expect(Hash::check('new-password', $freshUser->password))->toBeTrue()
            ->and(Hash::check('password', $freshUser->password))->toBeFalse()
            ->and($attemptingEvents)->toBe(2)
            ->and($failedEvents)->toBe(1);
    });

    it('does not authenticate without a code when the password is rehashed during challenge validation', function (string $panel): void {
        Notification::fake();
        Filament::setCurrentPanel($panel);

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->hasEmailAuthentication()
            ->create();

        $livewire = livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null);

        $retrievedUsers = 0;
        $rehashedPassword = Hash::make('password');

        Event::listen('eloquent.retrieved: ' . User::class, static function () use (&$retrievedUsers, $userToAuthenticate, $rehashedPassword): void {
            $retrievedUsers++;

            // The credentials and pending challenge have been read, but the challenge form has not.
            if ($retrievedUsers !== 2) {
                return;
            }

            $userToAuthenticate->newQuery()
                ->whereKey($userToAuthenticate->getKey())
                ->update(['password' => $rehashedPassword]);
        });

        $livewire
            ->call('authenticate')
            ->assertNoRedirect();

        $this->assertGuest();

        expect($userToAuthenticate->fresh()->password)->toBe($rehashedPassword);
    })->with(['app-authentication', 'email-authentication']);

    it('does not authenticate a different principal returned by the final credential lookup', function (): void {
        $initialUser = User::factory()->create();
        $differentUser = User::factory()->create();
        $email = $initialUser->email;
        $attemptingEvents = 0;

        Event::listen(Attempting::class, static function () use (&$attemptingEvents, $differentUser, $email, $initialUser): void {
            $attemptingEvents++;

            if ($attemptingEvents !== 2) {
                return;
            }

            $initialUser->update(['email' => 'replaced@example.com']);
            $differentUser->update(['email' => $email]);
        });

        livewire(Login::class)
            ->fillForm([
                'email' => $email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();

        expect($attemptingEvents)->toBe(2);
    });

    it('fires the `Attempting` and `Failed` events when authentication fails because the email is unknown', function (): void {
        Event::fake([Attempting::class, Failed::class]);

        livewire(Login::class)
            ->fillForm([
                'email' => 'nonexistent@example.com',
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        Event::assertDispatched(function (Attempting $event): bool {
            if ($event->guard !== 'web') {
                return false;
            }

            return $event->credentials === [
                'email' => 'nonexistent@example.com',
                'password' => 'password',
            ];
        });

        Event::assertDispatchedTimes(Attempting::class, 1);
        Event::assertDispatched(static fn (Failed $event): bool => ($event->guard === 'web') && ($event->user === null) && ($event->credentials === [
            'email' => 'nonexistent@example.com',
            'password' => 'password',
        ]));
        Event::assertDispatchedTimes(Failed::class, 1);
    });

    it('fires the `Attempting` event when authentication fails because the password is wrong', function (): void {
        Event::fake([Attempting::class]);

        $userToAuthenticate = User::factory()->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'incorrect-password',
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        Event::assertDispatched(function (Attempting $event) use ($userToAuthenticate): bool {
            if ($event->guard !== 'web') {
                return false;
            }

            return $event->credentials === [
                'email' => $userToAuthenticate->email,
                'password' => 'incorrect-password',
            ];
        });
    });

    it('cannot authenticate on unauthorized panel', function (): void {
        Event::fake([Failed::class]);

        $userToAuthenticate = User::factory()->create();

        Filament::setCurrentPanel('custom');

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();

        Event::assertDispatched(function (Failed $event) use ($userToAuthenticate): bool {
            if ($event->guard !== 'web') {
                return false;
            }

            if (! $event->user->is($userToAuthenticate)) {
                return false;
            }

            return $event->credentials === [
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ];
        });

        Event::assertDispatchedTimes(Failed::class, 1);
    });

    it('cannot reach the multi-factor challenge on a panel that `canAccessPanel()` denies', function (): void {
        Event::fake([Failed::class]);

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        Filament::setCurrentPanel('inaccessible-multi-factor-authentication');

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertSet('userUndertakingMultiFactorAuthentication', null)
            ->assertHasFormErrors(['email']);

        $this->assertGuest();

        Event::assertDispatched(function (Failed $event) use ($userToAuthenticate): bool {
            if ($event->guard !== 'web') {
                return false;
            }

            return $event->user->is($userToAuthenticate);
        });

        Event::assertDispatchedTimes(Failed::class, 1);
    });

    it('returns the same failure for a correct and an incorrect password on a panel that `canAccessPanel()` denies', function (): void {
        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        Filament::setCurrentPanel('inaccessible-multi-factor-authentication');

        $getFailure = function (string $password) use ($userToAuthenticate): array {
            $livewire = livewire(Login::class)
                ->fillForm([
                    'email' => $userToAuthenticate->email,
                    'password' => $password,
                ])
                ->call('authenticate');

            return [
                'userUndertakingMultiFactorAuthentication' => $livewire->get('userUndertakingMultiFactorAuthentication'),
                'errors' => $livewire->errors()->toArray(),
            ];
        };

        expect($getFailure('password'))->toEqual($getFailure('incorrect-password'));
    });

    it('does not send an email authentication code to a user that `canAccessPanel()` denies', function (): void {
        Notification::fake();

        $userToAuthenticate = User::factory()
            ->hasEmailAuthentication()
            ->create();

        Filament::setCurrentPanel('inaccessible-multi-factor-authentication');

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        Notification::assertNotSentTo($userToAuthenticate, VerifyEmailAuthentication::class);

        $this->assertGuest();
    });

    it('applies the same timebox padding to an incorrect password and to an account denied by `canAccessPanel()`', function (string $panel): void {
        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        Filament::setCurrentPanel($panel);

        // `Timebox` skips padding when a path already took longer than its duration, so
        // a duration that no runner can exceed keeps the padding independent of runner
        // speed. `Sleep` is faked, so the duration costs no real time.
        config()->set('auth.timebox_duration', 60_000_000);

        $getPadding = function (string $password) use ($userToAuthenticate): array {
            $padding = [];

            Sleep::fake();
            Sleep::whenFakingSleep(function ($duration) use (&$padding): void {
                $padding[] = $duration->totalMilliseconds;
            });

            livewire(Login::class)
                ->fillForm([
                    'email' => $userToAuthenticate->email,
                    'password' => $password,
                ])
                ->call('authenticate')
                ->assertHasFormErrors(['email']);

            return $padding;
        };

        expect($getPadding('password'))->toHaveCount(1)
            ->and($getPadding('incorrect-password'))->toHaveCount(1);
    })->with(['custom', 'inaccessible-multi-factor-authentication']);

    it('still presents the multi-factor challenge on a panel that `canAccessPanel()` allows (control)', function (): void {
        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        Filament::setCurrentPanel('app-authentication');

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertHasNoFormErrors();

        $this->assertGuest();
    });

});

describe('rate limiting', function (): void {
    it('can throttle authentication attempts', function (): void {
        $this->assertGuest();

        $userToAuthenticate = User::factory()->create();

        foreach (range(1, 5) as $attempt) {
            livewire(Login::class)
                ->fillForm([
                    'email' => $userToAuthenticate->email,
                    'password' => 'password',
                ])
                ->call('authenticate');

            $this->assertAuthenticated();

            auth()->logout();
        }

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotified();

        $this->assertGuest();
    });

});

describe('validation', function (): void {
    it('can validate `email` is required', function (): void {
        livewire(Login::class)
            ->fillForm(['email' => ''])
            ->call('authenticate')
            ->assertHasFormErrors(['email' => ['required']]);
    });

    it('can validate `email` is valid email', function (): void {
        livewire(Login::class)
            ->fillForm(['email' => 'invalid-email'])
            ->call('authenticate')
            ->assertHasFormErrors(['email' => ['email']]);
    });

    it('can validate `password` is required', function (): void {
        livewire(Login::class)
            ->fillForm(['password' => ''])
            ->call('authenticate')
            ->assertHasFormErrors(['password' => ['required']]);
    });

    it('can validate `password` is a string whether or not the email is registered', function (string $email, mixed $password): void {
        User::factory()->create(['email' => 'registered@example.com']);
        User::factory()->create([
            'email' => 'passwordless@example.com',
            'password' => Hash::make(''),
        ]);

        livewire(Login::class)
            ->fillForm([
                'email' => $email,
                'password' => $password,
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['password' => ['string']])
            ->assertHasNoFormErrors(['email']);
    })->with([
        'registered email' => 'registered@example.com',
        'registered email with an empty password' => 'passwordless@example.com',
        'unregistered email' => 'unregistered@example.com',
    ])->with([
        'array' => [['password']],
        'false' => [false],
    ]);

});

it('can fill the login form, authenticate, and redirect to the dashboard', function (): void {
    $user = User::factory()->create();

    visit(Filament::getLoginUrl())->inDarkMode()
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues();

    visit(Filament::getLoginUrl())
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues()
        ->type('input[type="email"]', $user->email)
        ->type('input[type="password"]', 'password')
        ->click('button[type="submit"]')
        ->assertPathIs('/')
        ->assertVisible('main#fi-main-content')
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues();

    visit(Filament::getUrl())->inDarkMode()
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues();
});

it('does not lock out a user when an attacker exhausts login attempts from a different IP', function (): void {
    $this->assertGuest();

    $userToAuthenticate = User::factory()->create();

    // Simulate an attacker exhausting login attempts from a different IP.
    $attackerIp = '192.168.1.100';
    $attackerKey = 'filament-login:' . sha1($attackerIp . '|' . $userToAuthenticate->email);

    foreach (range(1, 5) as $attempt) {
        RateLimiter::hit($attackerKey);
    }

    // The legitimate user on a different IP should still be able to log in.
    livewire(Login::class)
        ->fillForm([
            'email' => $userToAuthenticate->email,
            'password' => 'password',
        ])
        ->call('authenticate')
        ->assertRedirect(Filament::getUrl());

    $this->assertAuthenticatedAs($userToAuthenticate);
});

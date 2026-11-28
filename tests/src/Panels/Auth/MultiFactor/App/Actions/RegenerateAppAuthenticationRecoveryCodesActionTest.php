<?php

use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\Pages\EditProfile;
use Filament\Facades\Filament;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

use function Filament\Tests\livewire;
use function Pest\Laravel\actingAs;

uses(TestCase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel('app-authentication');

    actingAs(User::factory()
        ->hasAppAuthentication()
        ->create());
});

describe('regenerating codes', function (): void {
    it('can generate new recovery codes when valid challenge code is used', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        $recoveryCodes = $user->getAppAuthenticationRecoveryCodes();

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'code' => $appAuthentication->getCurrentCode($user),
                    'password' => 'password',
                ],
            )
            ->assertHasNoFormErrors()
            ->assertActionMounted([
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                TestAction::make('showNewRecoveryCodes')
                    ->arguments(function (array $actualArguments): bool {
                        if (blank($actualArguments['recoveryCodes'] ?? null)) {
                            return false;
                        }

                        if (count($actualArguments['recoveryCodes']) !== 8) {
                            return false;
                        }

                        foreach ($actualArguments['recoveryCodes'] as $recoveryCode) {
                            if (! is_string($recoveryCode)) {
                                return false;
                            }

                            if (blank($recoveryCode)) {
                                return false;
                            }
                        }

                        return true;
                    }),
            ]);

        expect($user->getAppAuthenticationRecoveryCodes())
            ->not()->toBe($recoveryCodes)
            ->toBeArray()
            ->toHaveCount(8);
    });

    it('can generate new recovery codes when the current user\'s password is used', function (): void {
        $user = auth()->user();

        $recoveryCodes = $user->getAppAuthenticationRecoveryCodes();

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                ['password' => 'password'],
            )
            ->assertHasNoFormErrors()
            ->assertActionMounted([
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                TestAction::make('showNewRecoveryCodes')
                    ->arguments(function (array $actualArguments): bool {
                        if (blank($actualArguments['recoveryCodes'] ?? null)) {
                            return false;
                        }

                        if (count($actualArguments['recoveryCodes']) !== 8) {
                            return false;
                        }

                        foreach ($actualArguments['recoveryCodes'] as $recoveryCode) {
                            if (! is_string($recoveryCode)) {
                                return false;
                            }

                            if (blank($recoveryCode)) {
                                return false;
                            }
                        }

                        return true;
                    }),
            ]);

        expect($user->getAppAuthenticationRecoveryCodes())
            ->not()->toBe($recoveryCodes)
            ->toBeArray()
            ->toHaveCount(8);
    });

    it('will not generate new recovery codes when an invalid code is used', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        $recoveryCodes = $user->getAppAuthenticationRecoveryCodes();

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'code' => ($appAuthentication->getCurrentCode($user) === '000000') ? '111111' : '000000',
                    'password' => 'password',
                ],
            )
            ->assertHasFormErrors()
            ->assertActionNotMounted([
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                TestAction::make('showNewRecoveryCodes'),
            ]);

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBe($recoveryCodes);
    });
});

describe('validation', function (): void {
    test('the user\'s current password is required', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        $recoveryCodes = $user->getAppAuthenticationRecoveryCodes();

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                ['code' => $appAuthentication->getCurrentCode($user)],
            )
            ->assertHasFormErrors([
                'password' => 'required',
            ])
            ->assertActionNotMounted([
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                TestAction::make('showNewRecoveryCodes'),
            ]);

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBe($recoveryCodes);
    });

    test('codes must be 6 digits', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        $recoveryCodes = $user->getAppAuthenticationRecoveryCodes();

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'code' => Str::limit($appAuthentication->getCurrentCode($user), limit: 5, end: ''),
                    'password' => 'password',
                ],
            )
            ->assertHasFormErrors([
                'code' => 'digits',
            ])
            ->assertActionNotMounted([
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                TestAction::make('showNewRecoveryCodes'),
            ]);

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBe($recoveryCodes);
    });

    test('the user\'s current password must be valid', function (): void {
        $user = auth()->user();

        $recoveryCodes = $user->getAppAuthenticationRecoveryCodes();

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                ['password' => 'incorrect-password'],
            )
            ->assertHasFormErrors([
                'password' => 'current_password',
            ])
            ->assertActionNotMounted([
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                TestAction::make('showNewRecoveryCodes'),
            ]);

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBe($recoveryCodes);
    });

    test('a one-time code is not consumed when the user\'s current password is invalid', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        $code = $appAuthentication->getCurrentCode($user);

        $livewire = livewire(EditProfile::class)
            ->mountAction(TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                ->schemaComponent('app', schema: 'content'))
            ->fillForm([
                'code' => $code,
                'password' => 'incorrect-password',
            ])
            ->callMountedAction()
            ->assertHasFormErrors([
                'password' => 'current_password',
            ]);

        $livewire
            ->fillForm([
                'code' => $code,
                'password' => 'password',
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertActionMounted([
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                TestAction::make('showNewRecoveryCodes'),
            ]);
    });
});

describe('throttling', function (): void {
    it('cannot bypass password throttling by changing action arguments', function (): void {
        $user = auth()->user();

        $recoveryCodes = $user->getAppAuthenticationRecoveryCodes();

        foreach (range(1, 5) as $attempt) {
            livewire(EditProfile::class)
                ->callAction(
                    TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                        ->schemaComponent('app', schema: 'content')
                        ->arguments(['nonce' => $attempt]),
                    ['password' => "incorrect-password-{$attempt}"],
                )
                ->assertHasFormErrors([
                    'password' => 'current_password',
                ]);
        }

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content')
                    ->arguments(['nonce' => 6]),
                ['password' => 'password'],
            )
            ->assertHasFormErrors([
                'password' => __('filament-panels::auth/multi-factor/app/actions/regenerate-recovery-codes.modal.form.code.messages.rate_limited'),
            ]);

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBe($recoveryCodes);
    });

    it('cannot bypass password throttling by changing action arguments when actions use database transactions', function (): void {
        $user = auth()->user();

        $recoveryCodes = $user->getAppAuthenticationRecoveryCodes();

        config()->set('cache.default', 'database');
        app()->forgetInstance(CacheRateLimiter::class);
        RateLimiter::clearResolvedInstances();

        Action::configureUsing(static fn (Action $action) => $action->databaseTransaction(), during: function () use ($recoveryCodes, $user): void {
            foreach (range(1, 5) as $attempt) {
                livewire(EditProfile::class)
                    ->callAction(
                        TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                            ->schemaComponent('app', schema: 'content')
                            ->arguments(['nonce' => $attempt]),
                        ['password' => "incorrect-password-{$attempt}"],
                    )
                    ->assertHasFormErrors([
                        'password' => 'current_password',
                    ]);
            }

            livewire(EditProfile::class)
                ->callAction(
                    TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                        ->schemaComponent('app', schema: 'content')
                        ->arguments(['nonce' => 6]),
                    ['password' => 'password'],
                )
                ->assertHasFormErrors([
                    'password' => __('filament-panels::auth/multi-factor/app/actions/regenerate-recovery-codes.modal.form.code.messages.rate_limited'),
                ]);

            expect($user->getAppAuthenticationRecoveryCodes())
                ->toBe($recoveryCodes);
        });
    });

    it('can throttle code verification attempts per user', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        $recoveryCodes = $user->getAppAuthenticationRecoveryCodes();

        // Pre-fill the per-user rate limiter to simulate 5 prior attempts
        $rateLimitingKey = 'filament:auth:regenerate_recovery_codes:rate_limit:' . Filament::getUserScopedAuthIdentifier($user);

        foreach (range(1, 5) as $attempt) {
            RateLimiter::hit($rateLimitingKey);
        }

        // Even with a valid code, the rate limit should block the attempt
        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'code' => $appAuthentication->getCurrentCode($user),
                    'password' => 'password',
                ],
            )
            ->assertHasFormErrors([
                'password' => __('filament-panels::auth/multi-factor/app/actions/regenerate-recovery-codes.modal.form.code.messages.rate_limited'),
            ])
            ->assertActionNotMounted([
                TestAction::make('regenerateAppAuthenticationRecoveryCodes')
                    ->schemaComponent('app', schema: 'content'),
                TestAction::make('showNewRecoveryCodes'),
            ]);

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBe($recoveryCodes);
    });
});

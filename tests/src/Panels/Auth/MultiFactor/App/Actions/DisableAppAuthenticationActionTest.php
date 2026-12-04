<?php

use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\Pages\EditProfile;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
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

    $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

    $this->recoveryCodes = $appAuthentication->generateRecoveryCodes();

    actingAs(User::factory()
        ->hasAppAuthentication($this->recoveryCodes)
        ->create());
});

describe('disabling authentication', function (): void {
    it('can disable authentication when valid challenge code is used', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationSecret())
            ->not()->toBeNull();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('disableAppAuthentication')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'code' => $appAuthentication->getCurrentCode($user),
                    'password' => 'password',
                ],
            )
            ->assertHasNoFormErrors();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeFalse();

        expect($user->getAppAuthenticationSecret())
            ->toBeEmpty();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeNull();
    });

    it('removes recovery codes when recovery is disabled', function (): void {
        // Recovery codes are stored on the user, so they may have been issued by another panel that is recoverable.
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders())
            ->recoverable(false);

        $user = auth()->user();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('disableAppAuthentication')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'code' => $appAuthentication->getCurrentCode($user),
                    'password' => 'password',
                ],
            )
            ->assertHasNoFormErrors();

        expect($user->getAppAuthenticationSecret())
            ->toBeEmpty();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeNull();
    });

    it('can disable authentication when a valid recovery code is used', function (): void {
        $user = auth()->user();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationSecret())
            ->not()->toBeNull();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);

        livewire(EditProfile::class)
            ->mountAction(TestAction::make('disableAppAuthentication')
                ->schemaComponent('app', schema: 'content'))
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent('code'))
            ->fillForm([
                'password' => 'password',
                'recoveryCode' => Arr::first($this->recoveryCodes),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeFalse();

        expect($user->getAppAuthenticationSecret())
            ->toBeEmpty();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeNull();
    });

    it('can disable authentication with a one-time code after enabling the recovery code field', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        // Having enabled the recovery code field, the user can still change their mind and confirm with
        // their one-time code, leaving the recovery code blank.
        livewire(EditProfile::class)
            ->mountAction(TestAction::make('disableAppAuthentication')
                ->schemaComponent('app', schema: 'content'))
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent('code'))
            ->fillForm([
                'code' => $appAuthentication->getCurrentCode($user),
                'password' => 'password',
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeFalse();
    });

    it('can disable authentication with a valid recovery code while an invalid one-time code is still entered', function (?string $code): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        if ($code === null) {
            $code = ($appAuthentication->getCurrentCode($user) === '000000') ? '111111' : '000000';

            while ($appAuthentication->verifyCode($code, $appAuthentication->getSecret($user))) {
                $code = sprintf('%06d', ((int) $code) + 1);
            }
        }

        // The user typed a wrong one-time code before switching to a recovery code, and it's still in the field.
        livewire(EditProfile::class)
            ->mountAction(TestAction::make('disableAppAuthentication')
                ->schemaComponent('app', schema: 'content'))
            ->fillForm([
                'code' => $code,
            ])
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent('code'))
            ->fillForm([
                'password' => 'password',
                'recoveryCode' => Arr::first($this->recoveryCodes),
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeFalse();
    })->with([
        'a complete code' => null,
        'a partial code' => '123',
        'a non-numeric code' => 'abcdef',
    ]);

    it('will not disable authentication when an invalid code is used', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationSecret())
            ->not()->toBeNull();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('disableAppAuthentication')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'code' => ($appAuthentication->getCurrentCode($user) === '000000') ? '111111' : '000000',
                    'password' => 'password',
                ],
            )
            ->assertHasFormErrors();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationSecret())
            ->not()->toBeNull();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);
    });
});

describe('validation', function (): void {
    test('the user\'s current password is required', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('disableAppAuthentication')
                    ->schemaComponent('app', schema: 'content'),
                ['code' => $appAuthentication->getCurrentCode($user)],
            )
            ->assertHasFormErrors([
                'password' => 'required',
            ]);

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();
    });

    test('the user\'s current password must be valid', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('disableAppAuthentication')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'code' => $appAuthentication->getCurrentCode($user),
                    'password' => 'incorrect-password',
                ],
            )
            ->assertHasFormErrors([
                'password' => 'current_password',
            ]);

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();
    });

    test('a recovery code is not consumed when the user\'s current password is invalid', function (): void {
        $user = auth()->user();

        $recoveryCode = Arr::first($this->recoveryCodes);

        $livewire = livewire(EditProfile::class)
            ->mountAction(TestAction::make('disableAppAuthentication')
                ->schemaComponent('app', schema: 'content'))
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent('code'))
            ->fillForm([
                'password' => 'incorrect-password',
                'recoveryCode' => $recoveryCode,
            ])
            ->callMountedAction()
            ->assertHasFormErrors([
                'password' => 'current_password',
            ]);

        expect($user->fresh()->getAppAuthenticationRecoveryCodes())
            ->toHaveCount(8);

        $livewire
            ->fillForm([
                'password' => 'password',
                'recoveryCode' => $recoveryCode,
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        expect($user->fresh()->getAppAuthenticationSecret())
            ->toBeEmpty();
    });

    test('a one-time code is still required when the recovery code field is enabled but left blank', function (): void {
        $user = auth()->user();

        // Enabling the recovery code field does not force the user down the recovery path: with the
        // recovery code left blank the one-time code is still required, so it can be used instead.
        livewire(EditProfile::class)
            ->mountAction(TestAction::make('disableAppAuthentication')
                ->schemaComponent('app', schema: 'content'))
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent('code'))
            ->fillForm(['password' => 'password'])
            ->callMountedAction()
            ->assertHasFormErrors([
                'code' => 'required',
            ]);

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();
    });

    test('a `recoveryCode` normalized to an empty value cannot disable app authentication', function (?string $code, bool $isValidationOnly): void {
        TextInput::configureUsing(
            static fn (TextInput $component): TextInput => $isValidationOnly
                ? $component->mutateStateForValidationUsing(static fn (?string $state): ?string => isset($state) ? Str::trim($state) : null)
                : $component->trim(),
            during: function () use ($code, $isValidationOnly): void {
                $user = auth()->user();

                livewire(EditProfile::class)
                    ->mountAction(TestAction::make('disableAppAuthentication')
                        ->schemaComponent('app', schema: 'content'))
                    ->callAction(TestAction::make('useRecoveryCode')
                        ->schemaComponent('code'))
                    ->fillForm([
                        'password' => 'password',
                        'code' => $code,
                        'recoveryCode' => "\u{200B}",
                    ])
                    ->callMountedAction()
                    ->assertHasFormErrors([
                        $isValidationOnly ? 'recoveryCode' : 'code',
                    ]);

                expect(filled($user->fresh()->getAppAuthenticationSecret()))
                    ->toBeTrue();

                expect($user->fresh()->getAppAuthenticationRecoveryCodes())
                    ->toHaveCount(8);
            },
        );
    })->with([
        'no one-time code' => null,
        'an invalid one-time code' => '123',
    ])->with([
        'trimming' => false,
        'validation-only normalization' => true,
    ]);

    test('codes are required without a recovery code', function (): void {
        $user = auth()->user();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationSecret())
            ->not()->toBeNull();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('disableAppAuthentication')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'code' => '',
                    'password' => 'password',
                ],
            )
            ->assertHasFormErrors([
                'code' => 'required',
            ]);

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationSecret())
            ->not()->toBeNull();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);
    });

    test('codes must be 6 digits', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationSecret())
            ->not()->toBeNull();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('disableAppAuthentication')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'code' => Str::limit($appAuthentication->getCurrentCode($user), limit: 5, end: ''),
                    'password' => 'password',
                ],
            )
            ->assertHasFormErrors([
                'code' => 'digits',
            ]);

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationSecret())
            ->not()->toBeNull();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);
    });
});

describe('recovery code failures', function (): void {
    it('will not disable authentication when a recovery code is submitted without enabling the recovery code field', function (string $recoveryCode): void {
        $user = auth()->user();

        // The recovery code field is hidden until the user chooses to use a recovery code, so a value
        // present in the field while it is hidden must be ignored and the one-time code remains required.
        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('disableAppAuthentication')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'password' => 'password',
                    'recoveryCode' => $recoveryCode,
                ],
            )
            ->assertHasFormErrors([
                'code' => 'required',
            ]);

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);
    })->with([
        'an arbitrary string' => 'invalid-recovery-code',
        'a value that is not blank but resembles a falsy value' => '0',
        'a single character' => 'x',
    ]);

    it('will not disable authentication with a valid recovery code that is submitted without enabling the recovery code field', function (): void {
        $user = auth()->user();

        // A valid recovery code should only be honored once the user has enabled the recovery code field;
        // while it is hidden the code is neither validated nor consumed.
        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('disableAppAuthentication')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'password' => 'password',
                    'recoveryCode' => Arr::first($this->recoveryCodes),
                ],
            )
            ->assertHasFormErrors([
                'code' => 'required',
            ]);

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);
    });

    it('will not disable authentication when an invalid recovery code is used', function (): void {
        $user = auth()->user();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationSecret())
            ->not()->toBeNull();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);

        livewire(EditProfile::class)
            ->mountAction(TestAction::make('disableAppAuthentication')
                ->schemaComponent('app', schema: 'content'))
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent('code'))
            ->fillForm([
                'password' => 'password',
                'recoveryCode' => 'invalid-recovery-code',
            ])
            ->callMountedAction()
            ->assertHasFormErrors();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationSecret())
            ->not()->toBeNull();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);
    });

    it('will not disable authentication with a recovery code if recovery is disabled', function (): void {
        Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders())
            ->recoverable(false);

        $user = auth()->user();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationSecret())
            ->not()->toBeNull();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);

        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('disableAppAuthentication')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'password' => 'password',
                    'recoveryCode' => Arr::first($this->recoveryCodes),
                ],
            )
            ->assertHasFormErrors();

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();

        expect($user->getAppAuthenticationSecret())
            ->not()->toBeNull();

        expect($user->getAppAuthenticationRecoveryCodes())
            ->toBeArray()
            ->toHaveCount(8);
    });
});

describe('throttling', function (): void {
    it('cannot bypass password throttling by changing action arguments', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        foreach (range(1, 5) as $attempt) {
            livewire(EditProfile::class)
                ->callAction(
                    TestAction::make('disableAppAuthentication')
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
                TestAction::make('disableAppAuthentication')
                    ->schemaComponent('app', schema: 'content')
                    ->arguments(['nonce' => 6]),
                [
                    'code' => $appAuthentication->getCurrentCode($user),
                    'password' => 'password',
                ],
            )
            ->assertHasFormErrors([
                'password' => __('filament-panels::auth/multi-factor/app/actions/disable.modal.form.code.messages.rate_limited'),
            ]);

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();
    });

    it('cannot bypass password throttling by changing action arguments when actions use database transactions', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        config()->set('cache.default', 'database');
        app()->forgetInstance(CacheRateLimiter::class);
        RateLimiter::clearResolvedInstances();

        Action::configureUsing(static fn (Action $action) => $action->databaseTransaction(), during: function () use ($appAuthentication, $user): void {
            foreach (range(1, 5) as $attempt) {
                livewire(EditProfile::class)
                    ->callAction(
                        TestAction::make('disableAppAuthentication')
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
                    TestAction::make('disableAppAuthentication')
                        ->schemaComponent('app', schema: 'content')
                        ->arguments(['nonce' => 6]),
                    [
                        'code' => $appAuthentication->getCurrentCode($user),
                        'password' => 'password',
                    ],
                )
                ->assertHasFormErrors([
                    'password' => __('filament-panels::auth/multi-factor/app/actions/disable.modal.form.code.messages.rate_limited'),
                ]);
        });

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();
    });

    it('can throttle code verification attempts per user', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $user = auth()->user();

        // Pre-fill the per-user rate limiter to simulate 5 prior attempts
        $rateLimitingKey = 'filament:auth:disable_app_authentication:rate_limit:' . Filament::getUserScopedAuthIdentifier($user);

        foreach (range(1, 5) as $attempt) {
            RateLimiter::hit($rateLimitingKey);
        }

        // Even with a valid code, the rate limit should block the attempt
        livewire(EditProfile::class)
            ->callAction(
                TestAction::make('disableAppAuthentication')
                    ->schemaComponent('app', schema: 'content'),
                [
                    'code' => $appAuthentication->getCurrentCode($user),
                    'password' => 'password',
                ],
            )
            ->assertHasFormErrors([
                'password' => __('filament-panels::auth/multi-factor/app/actions/disable.modal.form.code.messages.rate_limited'),
            ]);

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();
    });

    it('can throttle recovery code verification attempts per user', function (): void {
        $user = auth()->user();

        // Pre-fill the per-user rate limiter to simulate 5 prior attempts
        $rateLimitingKey = 'filament:auth:disable_app_authentication:rate_limit:' . Filament::getUserScopedAuthIdentifier($user);

        foreach (range(1, 5) as $attempt) {
            RateLimiter::hit($rateLimitingKey);
        }

        // Even with a valid recovery code, the rate limit should block the attempt
        livewire(EditProfile::class)
            ->mountAction(TestAction::make('disableAppAuthentication')
                ->schemaComponent('app', schema: 'content'))
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent('code'))
            ->fillForm([
                'password' => 'password',
                'recoveryCode' => Arr::first($this->recoveryCodes),
            ])
            ->callMountedAction()
            ->assertHasFormErrors([
                'password' => __('filament-panels::auth/multi-factor/app/actions/disable.modal.form.code.messages.rate_limited'),
            ]);

        expect(filled($user->getAppAuthenticationSecret()))
            ->toBeTrue();
    });
});

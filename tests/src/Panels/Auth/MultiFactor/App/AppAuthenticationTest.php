<?php

use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\TextInput;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Validated;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Lock;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PragmaRX\Google2FAQRCode\Google2FA;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel('app-authentication');
});

describe('authentication flow', function (): void {
    it('can render the challenge form after valid login credentials are successfully used', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        $livewire = livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->assertSet('userUndertakingMultiFactorAuthentication', null)
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->assertFormFieldExists(
                "{$appAuthentication->getId()}.code",
                'multiFactorChallengeForm',
                fn (OneTimeCodeInput $field): bool => $field->shouldSubmitOnCompletion(),
            );

        expect(decrypt($livewire->instance()->userUndertakingMultiFactorAuthentication))
            ->toBe([
                'identifier' => $userToAuthenticate->getAuthIdentifier(),
                'userKey' => Filament::getUserScopedAuthIdentifier($userToAuthenticate),
                'passwordKey' => hash('sha256', $userToAuthenticate->getAuthPassword()),
                'loginDataHash' => hash('sha256', serialize(Arr::except($livewire->get('data'), ['multiFactor']))),
            ]);

        $this->assertGuest();
    });

    it('will authenticate the user after a valid challenge code is used', function (): void {
        Event::fake([Validated::class]);

        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        $livewire = livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect();

        Event::assertNotDispatched(Validated::class);

        $livewire
            ->fillForm([
                $appAuthentication->getId() => [
                    'code' => $appAuthentication->getCurrentCode($userToAuthenticate),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getUrl());

        $this->assertAuthenticatedAs($userToAuthenticate);

        Event::assertDispatchedTimes(Validated::class, 1);
    });

    it('will make the recovery code field visible when the user requests it', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->assertFormFieldExists(
                "{$appAuthentication->getId()}.recoveryCode",
                'multiFactorChallengeForm',
                fn (TextInput $field): bool => $field->isHidden(),
            )
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent("{$appAuthentication->getId()}.code", schema: 'multiFactorChallengeForm'))
            ->assertFormFieldExists(
                "{$appAuthentication->getId()}.recoveryCode",
                'multiFactorChallengeForm',
                fn (TextInput $field): bool => $field->isVisible(),
            );
    });

    it('will authenticate the user after a valid recovery code is used', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($recoveryCodes = $appAuthentication->generateRecoveryCodes())
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent("{$appAuthentication->getId()}.code", schema: 'multiFactorChallengeForm'))
            ->fillForm([
                $appAuthentication->getId() => [
                    'recoveryCode' => Arr::random($recoveryCodes),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getUrl());

        $this->assertAuthenticatedAs($userToAuthenticate);
    });

    it('does not authenticate when the password changes during the multi-factor challenge', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($recoveryCodes = $appAuthentication->generateRecoveryCodes())
            ->create([
                'password' => Hash::make('password', ['rounds' => 4]),
            ]);

        config()->set('hashing.bcrypt.rounds', 5);
        Hash::forgetDrivers();

        $livewire = livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent("{$appAuthentication->getId()}.code", schema: 'multiFactorChallengeForm'));

        $failedEvents = 0;
        $passwordWasReset = false;
        $userClass = $userToAuthenticate::class;

        Event::listen(Failed::class, static function () use (&$failedEvents): void {
            $failedEvents++;
        });

        Event::listen("eloquent.saved: {$userClass}", static function (User $savedUser) use (&$passwordWasReset, $userToAuthenticate): void {
            if ($passwordWasReset || ($savedUser->getKey() !== $userToAuthenticate->getKey())) {
                return;
            }

            $passwordWasReset = true;

            $savedUser->newQuery()
                ->whereKey($savedUser->getKey())
                ->update(['password' => Hash::make('new-password')]);
        });

        $livewire
            ->fillForm([
                $appAuthentication->getId() => [
                    'recoveryCode' => Arr::random($recoveryCodes),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasFormErrors(['email'])
            ->assertNoRedirect();

        $this->assertGuest();

        $freshUser = $userToAuthenticate->fresh();

        expect(Hash::check('new-password', $freshUser->password))->toBeTrue()
            ->and(Hash::check('password', $freshUser->password))->toBeFalse()
            ->and($failedEvents)->toBe(1);
    });

    it('will authenticate the user with a one-time code after enabling the recovery code field', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($appAuthentication->generateRecoveryCodes())
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent("{$appAuthentication->getId()}.code", schema: 'multiFactorChallengeForm'))
            // Having enabled the recovery code field, the user can still change their mind and authenticate
            // with their one-time code, leaving the recovery code blank.
            ->fillForm([
                $appAuthentication->getId() => [
                    'code' => $appAuthentication->getCurrentCode($userToAuthenticate),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getUrl());

        $this->assertAuthenticatedAs($userToAuthenticate);
    });

    it('will authenticate the user with a valid recovery code while an invalid one-time code is still entered', function (?string $code): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($recoveryCodes = $appAuthentication->generateRecoveryCodes())
            ->create();

        if ($code === null) {
            $code = ($appAuthentication->getCurrentCode($userToAuthenticate) === '000000') ? '111111' : '000000';

            while ($appAuthentication->verifyCode($code, $appAuthentication->getSecret($userToAuthenticate))) {
                $code = sprintf('%06d', ((int) $code) + 1);
            }
        }

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            // The user typed a wrong one-time code before switching to a recovery code, and it's still in the field.
            ->fillForm([
                $appAuthentication->getId() => [
                    'code' => $code,
                ],
            ], 'multiFactorChallengeForm')
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent("{$appAuthentication->getId()}.code", schema: 'multiFactorChallengeForm'))
            ->fillForm([
                $appAuthentication->getId() => [
                    'recoveryCode' => Arr::first($recoveryCodes),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getUrl());

        $this->assertAuthenticatedAs($userToAuthenticate);

        expect($userToAuthenticate->fresh()->getAppAuthenticationRecoveryCodes())
            ->toHaveCount(count($recoveryCodes) - 1);
    })->with([
        'a complete code' => null,
        'a partial code' => '123',
        'a non-numeric code' => 'abcdef',
    ]);
});

describe('failure cases', function (): void {
    it('will not render the challenge form after invalid login credentials are used', function (): void {
        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'incorrect-password',
            ])
            ->assertSet('userUndertakingMultiFactorAuthentication', null)
            ->call('authenticate')
            ->assertSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect();

        $this->assertGuest();
    });

    it('will not render the challenge form if a user does not have multi-factor authentication enabled', function (): void {
        $userToAuthenticate = User::factory()->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->assertSet('userUndertakingMultiFactorAuthentication', null)
            ->call('authenticate')
            ->assertSet('userUndertakingMultiFactorAuthentication', null)
            ->assertRedirect(Filament::getUrl());

        $this->assertAuthenticatedAs($userToAuthenticate);
    });

    it('will not authenticate the user when an invalid challenge code is used', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->fillForm([
                $appAuthentication->getId() => [
                    'code' => ($appAuthentication->getCurrentCode($userToAuthenticate) === '000000')
                        ? '111111'
                        : '000000',
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasFormErrors([
                "{$appAuthentication->getId()}.code",
            ], 'multiFactorChallengeForm')
            ->assertNoRedirect();

        $this->assertGuest();
    });
});

describe('validation', function (): void {
    test('a one-time code is still required when the recovery code field is enabled but left blank', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($appAuthentication->generateRecoveryCodes())
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent("{$appAuthentication->getId()}.code", schema: 'multiFactorChallengeForm'))
            // Enabling the recovery code field does not force the user down the recovery path: with the
            // recovery code left blank the one-time code is still required, so it can be used instead.
            ->call('authenticate')
            ->assertHasFormErrors([
                "{$appAuthentication->getId()}.code" => 'required',
            ], 'multiFactorChallengeForm')
            ->assertNoRedirect();

        $this->assertGuest();
    });

    test('a one-time code is still required when the recovery code field is enabled directly through the form state but left blank', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($appAuthentication->generateRecoveryCodes())
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            // Enabling the recovery code field by writing directly to the state, rather than through the
            // action, must still leave the one-time code required while the recovery code is blank.
            ->set("data.multiFactor.{$appAuthentication->getId()}.useRecoveryCode", true)
            ->call('authenticate')
            ->assertHasFormErrors([
                "{$appAuthentication->getId()}.code" => 'required',
            ], 'multiFactorChallengeForm')
            ->assertNoRedirect();

        $this->assertGuest();
    });

    test('a `recoveryCode` normalized to an empty value cannot bypass app authentication', function (?string $code, bool $isValidationOnly): void {
        TextInput::configureUsing(
            static fn (TextInput $component): TextInput => $isValidationOnly
                ? $component->mutateStateForValidationUsing(static fn (?string $state): ?string => isset($state) ? Str::trim($state) : null)
                : $component->trim(),
            during: function () use ($code, $isValidationOnly): void {
                $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

                $userToAuthenticate = User::factory()
                    ->hasAppAuthentication($appAuthentication->generateRecoveryCodes())
                    ->create();

                livewire(Login::class)
                    ->fillForm([
                        'email' => $userToAuthenticate->email,
                        'password' => 'password',
                    ])
                    ->call('authenticate')
                    ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
                    ->assertNoRedirect()
                    ->callAction(TestAction::make('useRecoveryCode')
                        ->schemaComponent("{$appAuthentication->getId()}.code", schema: 'multiFactorChallengeForm'))
                    ->fillForm([
                        $appAuthentication->getId() => [
                            'code' => $code,
                            'recoveryCode' => "\u{200B}",
                        ],
                    ], 'multiFactorChallengeForm')
                    ->call('authenticate')
                    ->assertHasFormErrors([
                        $appAuthentication->getId() . ($isValidationOnly ? '.recoveryCode' : '.code'),
                    ], 'multiFactorChallengeForm')
                    ->assertNoRedirect();

                $this->assertGuest();

                expect($userToAuthenticate->fresh()->getAppAuthenticationRecoveryCodes())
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

    test('challenge codes are required', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->fillForm([
                $appAuthentication->getId() => [
                    'code' => '',
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasFormErrors([
                "{$appAuthentication->getId()}.code" => 'required',
            ], 'multiFactorChallengeForm')
            ->assertNoRedirect();

        $this->assertGuest();
    });

    test('challenge codes must be numeric', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->fillForm([
                $appAuthentication->getId() => [
                    'code' => Str::random(6),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasFormErrors([
                "{$appAuthentication->getId()}.code" => 'numeric',
            ], 'multiFactorChallengeForm')
            ->assertNoRedirect();

        $this->assertGuest();
    });

    test('challenge codes must be 6 digits', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->fillForm([
                $appAuthentication->getId() => [
                    'code' => Str::limit($appAuthentication->getCurrentCode($userToAuthenticate), limit: 5, end: ''),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasFormErrors([
                "{$appAuthentication->getId()}.code" => 'digits',
            ], 'multiFactorChallengeForm')
            ->assertNoRedirect();

        $this->assertGuest();
    });

    it('can validate `code` is a string', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->set("data.multiFactor.{$appAuthentication->getId()}.code", [])
            ->call('authenticate')
            ->assertHasErrors();

        $this->assertGuest();
    });
});

describe('recovery codes', function (): void {
    it('will not authenticate the user when a recovery code is submitted without enabling the recovery code field', function (string $recoveryCode): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            // The recovery code field is hidden until the user chooses to use a recovery code, so a value
            // present in the field while it is hidden must be ignored and the one-time code remains required.
            ->assertFormFieldExists(
                "{$appAuthentication->getId()}.recoveryCode",
                'multiFactorChallengeForm',
                fn (TextInput $field): bool => $field->isHidden(),
            )
            ->set("data.multiFactor.{$appAuthentication->getId()}.recoveryCode", $recoveryCode)
            ->call('authenticate')
            ->assertHasFormErrors([
                "{$appAuthentication->getId()}.code" => 'required',
            ], 'multiFactorChallengeForm')
            ->assertNoRedirect();

        $this->assertGuest();
    })->with([
        'an arbitrary string' => 'invalid-recovery-code',
        'a value that is not blank but resembles a falsy value' => '0',
        'a single character' => 'x',
    ]);

    it('will not authenticate the user with a valid recovery code that is submitted without enabling the recovery code field', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($recoveryCodes = $appAuthentication->generateRecoveryCodes())
            ->create();

        $recoveryCodeCount = count($userToAuthenticate->app_authentication_recovery_codes);

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            // A valid recovery code should only be honored once the user has enabled the recovery code
            // field; while it is hidden the code is neither validated nor consumed.
            ->set("data.multiFactor.{$appAuthentication->getId()}.recoveryCode", Arr::random($recoveryCodes))
            ->call('authenticate')
            ->assertHasFormErrors([
                "{$appAuthentication->getId()}.code" => 'required',
            ], 'multiFactorChallengeForm')
            ->assertNoRedirect();

        $this->assertGuest();

        expect($userToAuthenticate->refresh()->app_authentication_recovery_codes)
            ->toHaveCount($recoveryCodeCount);
    });

    it('will not authenticate the user when an invalid recovery code is used', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->assertFormFieldExists(
                "{$appAuthentication->getId()}.recoveryCode",
                'multiFactorChallengeForm',
                fn (TextInput $field): bool => $field->isHidden(),
            )
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent("{$appAuthentication->getId()}.code", schema: 'multiFactorChallengeForm'))
            ->assertFormFieldExists(
                "{$appAuthentication->getId()}.recoveryCode",
                'multiFactorChallengeForm',
                fn (TextInput $field): bool => $field->isVisible(),
            )
            ->fillForm([
                $appAuthentication->getId() => [
                    'recoveryCode' => 'invalid-recovery-code',
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasFormErrors([
                "{$appAuthentication->getId()}.recoveryCode",
            ], 'multiFactorChallengeForm')
            ->assertNoRedirect();

        $this->assertGuest();
    });

    it('will not authenticate the user with a recovery code when they do not have any', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        // Users who set up app authentication on a panel that is not recoverable do not have recovery codes.
        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->state(['app_authentication_recovery_codes' => null])
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent("{$appAuthentication->getId()}.code", schema: 'multiFactorChallengeForm'))
            ->fillForm([
                $appAuthentication->getId() => [
                    'recoveryCode' => 'invalid-recovery-code',
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasFormErrors([
                "{$appAuthentication->getId()}.recoveryCode",
            ], 'multiFactorChallengeForm')
            ->assertNoRedirect();

        $this->assertGuest();
    });

    it('will not authenticate the user with a valid recovery code if recovery is disabled', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders())
            ->recoverable(false);

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($recoveryCodes = $appAuthentication->generateRecoveryCodes())
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->fillForm([
                $appAuthentication->getId() => [
                    'recoveryCode' => Arr::random($recoveryCodes),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasErrors()
            ->assertNoRedirect();

        $this->assertGuest();
    });

    it('will not allow a recovery code to be used more than once', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($recoveryCodes = $appAuthentication->generateRecoveryCodes())
            ->create();

        $recoveryCodeToUse = Arr::first($recoveryCodes);

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent("{$appAuthentication->getId()}.code", schema: 'multiFactorChallengeForm'))
            ->fillForm([
                $appAuthentication->getId() => [
                    'recoveryCode' => $recoveryCodeToUse,
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getUrl());

        $this->assertAuthenticatedAs($userToAuthenticate);

        auth()->logout();

        $this->assertGuest();

        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->callAction(TestAction::make('useRecoveryCode')
                ->schemaComponent("{$appAuthentication->getId()}.code", schema: 'multiFactorChallengeForm'))
            ->fillForm([
                $appAuthentication->getId() => [
                    'recoveryCode' => $recoveryCodeToUse,
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasFormErrors([
                "{$appAuthentication->getId()}.recoveryCode",
            ], 'multiFactorChallengeForm')
            ->assertNoRedirect();

        $this->assertGuest();
    });

    it('will not preserve a recovery code when a stale user instance uses a different code', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($recoveryCodes = $appAuthentication->generateRecoveryCodes())
            ->create();

        $initialCount = count($userToAuthenticate->app_authentication_recovery_codes);

        $userInstanceA = User::find($userToAuthenticate->getKey());
        $userInstanceB = User::find($userToAuthenticate->getKey());

        expect($appAuthentication->verifyRecoveryCode($recoveryCodes[0], $userInstanceA))->toBeTrue();
        expect($appAuthentication->verifyRecoveryCode($recoveryCodes[1], $userInstanceB))->toBeTrue();

        $userToAuthenticate->refresh();

        expect($userToAuthenticate->app_authentication_recovery_codes)->toHaveCount($initialCount - 2);

        expect($appAuthentication->verifyRecoveryCode($recoveryCodes[0], $userToAuthenticate->fresh()))->toBeFalse();
    });

    it('will not allow the same recovery code to authenticate with a stale user instance', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($recoveryCodes = $appAuthentication->generateRecoveryCodes())
            ->create();

        $userInstanceA = User::find($userToAuthenticate->getKey());
        $userInstanceB = User::find($userToAuthenticate->getKey());

        $code = $recoveryCodes[0];

        expect($appAuthentication->verifyRecoveryCode($code, $userInstanceA))->toBeTrue();
        expect($appAuthentication->verifyRecoveryCode($code, $userInstanceB))->toBeFalse();
    });

    it('consumes a recovery code when the cache store returns `NoLock`', function (): void {
        Cache::extend('no-lock-recovery', fn (): Repository => new Repository(new NullStore));
        config()->set('cache.default', 'no-lock-recovery');
        config()->set('cache.stores.no-lock-recovery', ['driver' => 'no-lock-recovery']);

        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($recoveryCodes = $appAuthentication->generateRecoveryCodes())
            ->create();

        expect($appAuthentication->verifyRecoveryCode($recoveryCodes[0], $userToAuthenticate))->toBeTrue()
            ->and($appAuthentication->verifyRecoveryCode($recoveryCodes[0], $userToAuthenticate))->toBeFalse();
    });

    it('does not verify a recovery code when `save()` is cancelled', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($recoveryCodes = $appAuthentication->generateRecoveryCodes())
            ->create();

        $storedRecoveryCodes = $userToAuthenticate->getAppAuthenticationRecoveryCodes();

        Event::listen('eloquent.saving: ' . User::class, static function (User $user) use ($userToAuthenticate): ?bool {
            return ($user->getKey() === $userToAuthenticate->getKey()) ? false : null;
        });

        expect(fn (): bool => $appAuthentication->verifyRecoveryCode($recoveryCodes[0], $userToAuthenticate))
            ->toThrow(RuntimeException::class, 'Failed to save app authentication recovery codes.');

        expect($userToAuthenticate->fresh()->getAppAuthenticationRecoveryCodes())->toBe($storedRecoveryCodes);
    });
});

describe('security', function (): void {
    it('does not count the multi-factor challenge as a login attempt', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        foreach (range(1, 4) as $attempt) {
            livewire(Login::class)
                ->fillForm([
                    'email' => $userToAuthenticate->email,
                    'password' => 'incorrect-password',
                ])
                ->call('authenticate')
                ->assertHasFormErrors(['email']);
        }

        // The 5th login attempt starts the challenge, so submitting it would have been the 6th.
        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->fillForm([
                $appAuthentication->getId() => [
                    'code' => $appAuthentication->getCurrentCode($userToAuthenticate),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertNotNotified()
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getUrl());

        $this->assertAuthenticatedAs($userToAuthenticate);
    });

    it('does not let a replayed multi-factor challenge exempt login attempts for another user from the rate limit', function (): void {
        $challengedUser = User::factory()
            ->hasAppAuthentication()
            ->create();

        $otherUser = User::factory()
            ->hasAppAuthentication()
            ->create();

        $livewire = livewire(Login::class)
            ->fillForm([
                'email' => $challengedUser->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null);

        // Livewire snapshots can be replayed, so restoring the state with the started challenge
        // before each attempt is what a client sending that snapshot again would do.
        $lastState = new ReflectionProperty($livewire, 'lastState');
        $challengeState = $lastState->getValue($livewire);

        foreach (range(1, 4) as $attempt) {
            $lastState->setValue($livewire, $challengeState);

            $livewire
                ->fillForm([
                    'email' => $otherUser->email,
                    'password' => 'incorrect-password',
                ])
                ->call('authenticate')
                ->assertHasFormErrors(['email']);
        }

        // The challenge's own login attempt and the 4 attempts for another user spend all 5.
        $lastState->setValue($livewire, $challengeState);

        $livewire
            ->fillForm([
                'email' => $otherUser->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotified()
            ->assertHasNoFormErrors();

        $this->assertGuest();
    });

    it('does not let a replayed multi-factor challenge exempt changed passwords for the same user from the rate limit', function (): void {
        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        $livewire = livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null);

        $lastState = new ReflectionProperty($livewire, 'lastState');
        $challengeState = $lastState->getValue($livewire);

        $userToAuthenticate->update([
            'password' => Hash::make('new-password'),
        ]);

        foreach (range(1, 4) as $attempt) {
            $lastState->setValue($livewire, $challengeState);

            $livewire
                ->fillForm([
                    'email' => $userToAuthenticate->email,
                    'password' => "incorrect-password-{$attempt}",
                ])
                ->call('authenticate')
                ->assertHasFormErrors(['email']);
        }

        $lastState->setValue($livewire, $challengeState);

        $livewire
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'new-password',
            ])
            ->call('authenticate')
            ->assertNotified()
            ->assertHasNoFormErrors();

        $this->assertGuest();
    });

    it('does not call `getCredentialsFromFormData()` before rate limiting a replayed multi-factor challenge', function (): void {
        $challengedUser = User::factory()
            ->hasAppAuthentication()
            ->create();

        $otherUser = User::factory()
            ->hasAppAuthentication()
            ->create();

        CountingCredentialsLogin::$credentialsFromFormDataCallCount = 0;

        $livewire = livewire(CountingCredentialsLogin::class)
            ->fillForm([
                'email' => $challengedUser->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null);

        $lastState = new ReflectionProperty($livewire, 'lastState');
        $challengeState = $lastState->getValue($livewire);

        foreach (range(1, 4) as $attempt) {
            $lastState->setValue($livewire, $challengeState);

            $livewire
                ->fillForm([
                    'email' => $otherUser->email,
                    'password' => 'incorrect-password',
                ])
                ->call('authenticate')
                ->assertHasFormErrors(['email']);
        }

        $credentialsFromFormDataCallCount = CountingCredentialsLogin::$credentialsFromFormDataCallCount;

        $lastState->setValue($livewire, $challengeState);

        $livewire
            ->fillForm([
                'email' => $otherUser->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotified()
            ->assertHasNoFormErrors();

        expect(CountingCredentialsLogin::$credentialsFromFormDataCallCount)
            ->toBe($credentialsFromFormDataCallCount);
    });

    it('does not validate credentials after a multi-factor challenge submission is rate limited', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        CountingCredentialsLogin::$credentialsFromFormDataCallCount = 0;

        $livewire = livewire(CountingCredentialsLogin::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null);

        $invalidCode = ($appAuthentication->getCurrentCode($userToAuthenticate) === '000000')
            ? '111111'
            : '000000';

        foreach (range(1, 5) as $attempt) {
            $livewire
                ->fillForm([
                    $appAuthentication->getId() => [
                        'code' => $invalidCode,
                    ],
                ], 'multiFactorChallengeForm')
                ->call('authenticate')
                ->assertNoRedirect();
        }

        $credentialsFromFormDataCallCount = CountingCredentialsLogin::$credentialsFromFormDataCallCount;

        $livewire
            ->fillForm([
                $appAuthentication->getId() => [
                    'code' => $appAuthentication->getCurrentCode($userToAuthenticate),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertNotified()
            ->assertNoRedirect();

        expect(CountingCredentialsLogin::$credentialsFromFormDataCallCount)
            ->toBe($credentialsFromFormDataCallCount);

        $this->assertGuest();
    });

    it('still rate limits login attempts made after the multi-factor challenge has started', function (): void {
        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        $livewire = livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null);

        // The challenge's login attempt and the 4 incorrect attempts spend all 5.
        foreach (range(1, 4) as $attempt) {
            $livewire
                ->fillForm([
                    'email' => $userToAuthenticate->email,
                    'password' => 'incorrect-password',
                ])
                ->call('authenticate')
                ->assertSet('userUndertakingMultiFactorAuthentication', null);
        }

        $livewire
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotified()
            ->assertSet('userUndertakingMultiFactorAuthentication', null);

        $this->assertGuest();
    });

    it('can throttle multi-factor challenge attempts per user', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        // Clear the IP-based rate limiter between attempts to isolate the
        // user-based rate limit (simulates an attacker rotating IPs).
        $clearIpRateLimiter = function (): void {
            RateLimiter::clear('livewire-rate-limiter:' . sha1(Login::class . '|authenticate|' . request()->ip()));
        };

        $livewire = livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect();

        $invalidCode = ($appAuthentication->getCurrentCode($userToAuthenticate) === '000000')
            ? '111111'
            : '000000';

        foreach (range(1, 5) as $attempt) {
            $clearIpRateLimiter();

            $livewire
                ->fillForm([
                    $appAuthentication->getId() => [
                        'code' => $invalidCode,
                    ],
                ], 'multiFactorChallengeForm')
                ->call('authenticate')
                ->assertNoRedirect();
        }

        $clearIpRateLimiter();

        // The 6th attempt should be rate limited by user ID, even with a valid code
        $livewire
            ->fillForm([
                $appAuthentication->getId() => [
                    'code' => $appAuthentication->getCurrentCode($userToAuthenticate),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertNotified()
            ->assertNoRedirect();

        $this->assertGuest();

        $clearIpRateLimiter();

        // A different user should not be affected by the first user's rate limit
        $secondUser = User::factory()
            ->hasAppAuthentication()
            ->create();

        livewire(Login::class)
            ->fillForm([
                'email' => $secondUser->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->fillForm([
                $appAuthentication->getId() => [
                    'code' => $appAuthentication->getCurrentCode($secondUser),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getUrl());

        $this->assertAuthenticatedAs($secondUser);
    });

    it('will not allow a TOTP code to be reused within the same time window', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        $validCode = $appAuthentication->getCurrentCode($userToAuthenticate);

        // First login with the TOTP code should succeed
        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->fillForm([
                $appAuthentication->getId() => [
                    'code' => $validCode,
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getUrl());

        $this->assertAuthenticatedAs($userToAuthenticate);

        auth()->logout();

        $this->assertGuest();

        // Second login with the same TOTP code should fail (replay protection)
        livewire(Login::class)
            ->fillForm([
                'email' => $userToAuthenticate->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotSet('userUndertakingMultiFactorAuthentication', null)
            ->assertNoRedirect()
            ->fillForm([
                $appAuthentication->getId() => [
                    'code' => $validCode,
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertHasFormErrors([
                "{$appAuthentication->getId()}.code",
            ], 'multiFactorChallengeForm')
            ->assertNoRedirect();

        $this->assertGuest();
    });

    it('will not allow a TOTP code from an earlier time window to be used after a newer code', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        $secret = $appAuthentication->getSecret($userToAuthenticate);

        $google2FA = app(Google2FA::class);

        $timestamp = $google2FA->getTimestamp();
        $earlierCode = $google2FA->oathTotp($secret, $timestamp - 4);
        $currentCode = $google2FA->oathTotp($secret, $timestamp);

        expect($appAuthentication->verifyCode($currentCode, $secret, shouldPreventCodeReuse: true))->toBeTrue();
        expect($appAuthentication->verifyCode($earlierCode, $secret, shouldPreventCodeReuse: true))->toBeFalse();
    });

    it('preserves TOTP replay protection across current and legacy cache keys', function (?int $currentOffset, ?int $legacyOffset): void {
        $appAuthentication = AppAuthentication::make();
        $userToAuthenticate = User::factory()->hasAppAuthentication()->create();
        $secret = $appAuthentication->getSecret($userToAuthenticate);
        $google2FA = app(Google2FA::class);
        $timestamp = $google2FA->getTimestamp();
        $cacheKey = 'filament:auth:app_authentication:code:' . hash('sha256', $secret);
        $legacyCacheKey = 'filament.app_authentication_codes.' . md5($secret);

        if ($currentOffset !== null) {
            Cache::forever($cacheKey, $timestamp + $currentOffset);
        }

        if ($legacyOffset !== null) {
            Cache::forever($legacyCacheKey, (string) ($timestamp + $legacyOffset));
        }

        expect($appAuthentication->verifyCode($google2FA->oathTotp($secret, $timestamp), $secret, shouldPreventCodeReuse: true))->toBeFalse()
            ->and($appAuthentication->verifyCode($google2FA->oathTotp($secret, $timestamp + 1), $secret, shouldPreventCodeReuse: true))->toBeTrue()
            ->and(Cache::get($cacheKey))->toBe($timestamp + 1)
            ->and(Cache::get($legacyCacheKey))->toBe($timestamp + 1);

        // A legacy worker may advance its watermark after the new key has been written.
        Cache::forever($legacyCacheKey, $timestamp + 2);

        expect($appAuthentication->verifyCode($google2FA->oathTotp($secret, $timestamp + 2), $secret, shouldPreventCodeReuse: true))->toBeFalse();
    })->with([
        'legacy only' => [null, 0],
        'current only' => [0, null],
        'legacy newer' => [-1, 0],
        'current newer' => [0, -1],
    ]);

    it('will not allow a TOTP code from a future time window to be reused', function (): void {
        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        $secret = $appAuthentication->getSecret($userToAuthenticate);

        $google2FA = app(Google2FA::class);

        $futureCode = $google2FA->oathTotp($secret, $google2FA->getTimestamp() + 1);

        expect($appAuthentication->verifyCode($futureCode, $secret, shouldPreventCodeReuse: true))->toBeTrue();
        expect($appAuthentication->verifyCode($futureCode, $secret, shouldPreventCodeReuse: true))->toBeFalse();
    });

    it('can prevent sequential TOTP code reuse when the cache store does not support locks', function (): void {
        Cache::extend('non-locking', fn (): Repository => new Repository(new NonLockingCacheStore));
        config()->set('cache.stores.non-locking', ['driver' => 'non-locking']);
        config()->set('cache.default', 'non-locking');

        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        $secret = $appAuthentication->getSecret($userToAuthenticate);
        $code = $appAuthentication->getCurrentCode($userToAuthenticate);

        expect($appAuthentication->verifyCode($code, $secret, shouldPreventCodeReuse: true))->toBeTrue()
            ->and($appAuthentication->verifyCode($code, $secret, shouldPreventCodeReuse: true))->toBeFalse();
    });

    it('does not verify a TOTP code when the replay watermark cannot be persisted', function (): void {
        Cache::extend('failed-write', fn (): Repository => new Repository(new FailedWriteCacheStore));
        config()->set('cache.default', 'failed-write');
        config()->set('cache.stores.failed-write', ['driver' => 'failed-write']);

        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        expect($appAuthentication->verifyCode(
            $appAuthentication->getCurrentCode($userToAuthenticate),
            $appAuthentication->getSecret($userToAuthenticate),
            shouldPreventCodeReuse: true,
        ))->toBeFalse();
    });

    it('does not verify a TOTP code when cache lock ownership is lost', function (): void {
        Cache::extend('lost-lock-ownership', fn (): Repository => new Repository(new LostLockOwnershipCacheStore));
        config()->set('cache.default', 'lost-lock-ownership');
        config()->set('cache.stores.lost-lock-ownership', ['driver' => 'lost-lock-ownership']);

        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        $secret = $appAuthentication->getSecret($userToAuthenticate);

        expect($appAuthentication->verifyCode(
            $appAuthentication->getCurrentCode($userToAuthenticate),
            $secret,
            shouldPreventCodeReuse: true,
        ))->toBeFalse()
            ->and(Cache::get('filament.app_authentication_codes.' . md5($secret)))->toBeNull()
            ->and(Cache::get('filament:auth:app_authentication:code:' . hash('sha256', $secret)))->toBeNull();
    });

    it('does not move the TOTP replay watermark backwards after a cache lock expires', function (): void {
        $google2FA = new OverlappingGoogle2FA;
        $appAuthentication = new AppAuthentication($google2FA);
        $concurrentAppAuthentication = AppAuthentication::make();

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        $secret = $appAuthentication->getSecret($userToAuthenticate);
        $timestamp = $google2FA->getTimestamp();
        $olderCode = $google2FA->oathTotp($secret, $timestamp);
        $newerCode = $google2FA->oathTotp($secret, $timestamp + 2);
        $newerCodeWasVerified = null;

        $google2FA->beforeVerificationReturns(function () use ($concurrentAppAuthentication, $newerCode, $secret, &$newerCodeWasVerified): void {
            $this->travel(61)->seconds();

            $newerCodeWasVerified = $concurrentAppAuthentication->verifyCode($newerCode, $secret, shouldPreventCodeReuse: true);
        });

        expect($appAuthentication->verifyCode($olderCode, $secret, shouldPreventCodeReuse: true))->toBeFalse()
            ->and($newerCodeWasVerified)->toBeTrue()
            ->and($appAuthentication->verifyCode($newerCode, $secret, shouldPreventCodeReuse: true))->toBeFalse();
    });

    it('does not consume a recovery code when cache lock ownership is lost', function (): void {
        Cache::extend('lost-lock-ownership', fn (): Repository => new Repository(new LostLockOwnershipCacheStore));
        config()->set('cache.default', 'lost-lock-ownership');
        config()->set('cache.stores.lost-lock-ownership', ['driver' => 'lost-lock-ownership']);

        $appAuthentication = Arr::first(Filament::getCurrentOrDefaultPanel()->getMultiFactorAuthenticationProviders());

        $userToAuthenticate = User::factory()
            ->hasAppAuthentication($recoveryCodes = $appAuthentication->generateRecoveryCodes())
            ->create();

        $storedRecoveryCodes = $userToAuthenticate->getAppAuthenticationRecoveryCodes();

        expect($appAuthentication->verifyRecoveryCode(Arr::first($recoveryCodes), $userToAuthenticate))->toBeFalse()
            ->and($userToAuthenticate->fresh()->getAppAuthenticationRecoveryCodes())->toBe($storedRecoveryCodes);
    });

    it('will not allow a TOTP code accepted with a smaller `codeWindow()` to be replayed by a larger `codeWindow()`', function (): void {
        $userToAuthenticate = User::factory()
            ->hasAppAuthentication()
            ->create();

        $shortWindowAppAuthentication = AppAuthentication::make()->codeWindow(0);
        $largeWindowAppAuthentication = AppAuthentication::make()->codeWindow(8);
        $secret = $shortWindowAppAuthentication->getSecret($userToAuthenticate);
        $code = $shortWindowAppAuthentication->getCurrentCode($userToAuthenticate);

        expect($shortWindowAppAuthentication->verifyCode($code, $secret, shouldPreventCodeReuse: true))->toBeTrue();

        $this->travel(61)->seconds();

        expect($largeWindowAppAuthentication->verifyCode($code, $secret, shouldPreventCodeReuse: true))->toBeFalse();
    });
});

/**
 * A cache store that implements `Store` but not `LockProvider`, like `ApcStore`,
 * `StorageStore`, `SessionStore` and many third-party cache drivers.
 */
class NonLockingCacheStore implements Store
{
    /** @var array<string, mixed> */
    protected array $data = [];

    public function get($key): mixed
    {
        return $this->data[$key] ?? null;
    }

    /**
     * @param  array<string>  $keys
     * @return array<string, mixed>
     */
    public function many(array $keys): array
    {
        return array_map(fn (string $key): mixed => $this->get($key), array_combine($keys, $keys));
    }

    public function put($key, $value, $seconds): bool
    {
        $this->data[$key] = $value;

        return true;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function putMany(array $values, $seconds): bool
    {
        foreach ($values as $key => $value) {
            $this->put($key, $value, $seconds);
        }

        return true;
    }

    public function increment($key, $value = 1): int
    {
        return $this->data[$key] = ((int) ($this->data[$key] ?? 0)) + $value;
    }

    public function decrement($key, $value = 1): int
    {
        return $this->increment($key, -$value);
    }

    public function forever($key, $value): bool
    {
        return $this->put($key, $value, 0);
    }

    public function forget($key): bool
    {
        unset($this->data[$key]);

        return true;
    }

    public function flush(): bool
    {
        $this->data = [];

        return true;
    }

    public function touch($key, $ttl): bool
    {
        return true;
    }

    public function getPrefix(): string
    {
        return '';
    }
}

class CountingCredentialsLogin extends Login
{
    public static int $credentialsFromFormDataCallCount = 0;

    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        static::$credentialsFromFormDataCallCount++;

        return parent::getCredentialsFromFormData($data);
    }
}

class LostLockOwnershipCacheStore extends ArrayStore
{
    public function lock($name, $seconds = 0, $owner = null): Lock
    {
        return new LostLockOwnershipCacheLock($name, $seconds, $owner);
    }
}

class FailedWriteCacheStore extends ArrayStore
{
    public function forever($key, $value): bool
    {
        return false;
    }
}

class OverlappingGoogle2FA extends Google2FA
{
    protected ?Closure $beforeVerificationReturns = null;

    public function beforeVerificationReturns(Closure $callback): void
    {
        $this->beforeVerificationReturns = $callback;
    }

    public function verifyKeyNewer(
        #[SensitiveParameter]
        $secret,
        #[SensitiveParameter]
        $key,
        $oldTimestamp,
        $window = null,
        $timestamp = null,
    ) {
        $verifiedTimestamp = parent::verifyKeyNewer($secret, $key, $oldTimestamp, $window, $timestamp);
        $callback = $this->beforeVerificationReturns;
        $this->beforeVerificationReturns = null;
        $callback?->__invoke();

        return $verifiedTimestamp;
    }
}

class LostLockOwnershipCacheLock extends Lock
{
    public function acquire(): bool
    {
        return true;
    }

    public function release(): bool
    {
        return true;
    }

    protected function getCurrentOwner(): ?string
    {
        return 'different-owner';
    }

    public function forceRelease(): void {}
}

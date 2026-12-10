<?php

namespace Filament\Auth\MultiFactor\App\Actions;

use Closure;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\MultiFactorLoginWindow;
use Filament\Facades\Filament;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsIconAlias;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use SensitiveParameter;

class DisableAppAuthenticationAction
{
    public static function make(AppAuthentication $appAuthentication): Action
    {
        $isRecoverable = $appAuthentication->isRecoverable();
        $rateLimitAuthenticationAttempt = static function (string $passwordStatePath): void {
            $rateLimitingKey = 'filament:auth:disable_app_authentication:rate_limit:' . Filament::getUserScopedAuthIdentifier();

            if (RateLimiter::tooManyAttempts($rateLimitingKey, maxAttempts: 5)) {
                throw ValidationException::withMessages([
                    $passwordStatePath => __('filament-panels::auth/multi-factor/app/actions/disable.modal.form.code.messages.rate_limited'),
                ]);
            }

            RateLimiter::hit($rateLimitingKey);
        };

        $passwordInput = TextInput::make('password')
            ->label(__('filament-panels::auth/multi-factor/app/actions/disable.modal.form.password.label'))
            ->validationAttribute(__('filament-panels::auth/multi-factor/app/actions/disable.modal.form.password.validation_attribute'))
            // Stop before `current_password` hashes state that failed type validation.
            ->rule('bail')
            ->string()
            ->currentPassword(guard: Filament::getAuthGuard())
            ->password()
            ->revealable(Filament::arePasswordsRevealable())
            ->required()
            ->dehydrated(false);

        return Action::make('disableAppAuthentication')
            ->label(__('filament-panels::auth/multi-factor/app/actions/disable.label'))
            ->color('danger')
            ->icon(FilamentIcon::resolve(PanelsIconAlias::AUTH_MULTI_FACTOR_APP_ACTIONS_DISABLE) ?? Heroicon::LockOpen)
            ->link()
            ->modalWidth(Width::Medium)
            ->modalIcon(FilamentIcon::resolve(PanelsIconAlias::AUTH_MULTI_FACTOR_APP_ACTIONS_DISABLE_MODAL) ?? Heroicon::OutlinedLockOpen)
            ->modalHeading(__('filament-panels::auth/multi-factor/app/actions/disable.modal.heading'))
            ->modalDescription(__('filament-panels::auth/multi-factor/app/actions/disable.modal.description'))
            ->schema([
                $passwordInput,
                OneTimeCodeInput::make('code')
                    ->label(__('filament-panels::auth/multi-factor/app/actions/disable.modal.form.code.label'))
                    ->belowContent(fn (Get $get): Action => Action::make('useRecoveryCode')
                        ->label(__('filament-panels::auth/multi-factor/app/actions/disable.modal.form.code.actions.use_recovery_code.label'))
                        ->link()
                        ->action(fn (Set $set) => $set('useRecoveryCode', true))
                        ->visible(fn (): bool => $isRecoverable && (! $get('useRecoveryCode'))))
                    ->validationAttribute(__('filament-panels::auth/multi-factor/app/actions/disable.modal.form.code.validation_attribute'))
                    ->required(fn (Get $get): bool => (! $isRecoverable) || (! $get('useRecoveryCode')) || blank($get('recoveryCode')))
                    ->dehydrated(fn (Get $get): bool => (! $isRecoverable) || (! $get('useRecoveryCode')) || blank($get('recoveryCode')))
                    ->validatedWhenNotDehydrated(false)
                    ->rule(function () use ($appAuthentication): Closure {
                        return function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($appAuthentication): void {
                            if (is_string($value) && $appAuthentication->verifyCode($value, shouldPreventCodeReuse: true)) {
                                return;
                            }

                            $fail(__('filament-panels::auth/multi-factor/app/actions/disable.modal.form.code.messages.invalid'));
                        };
                    }),
                TextInput::make('recoveryCode')
                    ->label(__('filament-panels::auth/multi-factor/app/actions/disable.modal.form.recovery_code.label'))
                    ->validationAttribute(__('filament-panels::auth/multi-factor/app/actions/disable.modal.form.recovery_code.validation_attribute'))
                    ->password()
                    ->revealable(Filament::arePasswordsRevealable())
                    ->autocomplete('one-time-code')
                    // Validate the normalized value without making the input natively required when a one-time code is used.
                    ->rule('required', fn (Get $get): bool => filled($get('recoveryCode')))
                    ->rule(function () use ($appAuthentication): Closure {
                        return function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($appAuthentication): void {
                            if (blank($value)) {
                                return;
                            }

                            if (is_string($value) && $appAuthentication->verifyRecoveryCode($value)) {
                                return;
                            }

                            $fail(__('filament-panels::auth/multi-factor/app/actions/disable.modal.form.recovery_code.messages.invalid'));
                        };
                    })
                    ->visible(fn (Get $get): bool => $isRecoverable && $get('useRecoveryCode'))
                    ->live(onBlur: true),
            ])
            ->beforeFormValidated(function (Component $livewire) use ($passwordInput, $rateLimitAuthenticationAttempt): void {
                $passwordStatePath = $passwordInput->getStatePath();

                $rateLimitAuthenticationAttempt($passwordStatePath);

                $livewire->validateOnly(
                    $passwordStatePath,
                    [$passwordStatePath => $passwordInput->getValidationRules()],
                    attributes: [$passwordStatePath => $passwordInput->getValidationAttribute()],
                );
            })
            ->modalSubmitAction(fn (Action $action) => $action
                ->label(__('filament-panels::auth/multi-factor/app/actions/disable.modal.actions.submit.label')))
            ->action(function () use ($appAuthentication): void {
                /** @var HasAppAuthentication $user */
                $user = Filament::auth()->user();

                DB::transaction(function () use ($appAuthentication, $user): void {
                    $appAuthentication->saveSecret($user, null);

                    // Recovery codes are stored on the user and shared by every panel, so they must be removed
                    // even when this panel does not use recovery codes.
                    if ($user instanceof HasAppAuthenticationRecovery) {
                        $appAuthentication->saveRecoveryCodes($user, null);
                    }
                });

                if ($user instanceof Authenticatable) {
                    app(MultiFactorLoginWindow::class)->revokeForUser($user);
                }

                Notification::make()
                    ->title(__('filament-panels::auth/multi-factor/app/actions/disable.notifications.disabled.title'))
                    ->success()
                    ->icon(FilamentIcon::resolve(PanelsIconAlias::AUTH_MULTI_FACTOR_APP_ACTIONS_DISABLE_NOTIFICATION) ?? Heroicon::OutlinedLockOpen)
                    ->send();
            })
            // Failed attempts must remain counted when the rate limiter uses the database cache store.
            ->databaseTransaction(false)
            ->rateLimit(5);
    }
}

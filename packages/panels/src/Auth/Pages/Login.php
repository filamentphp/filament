<?php

namespace Filament\Auth\Pages;

use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Auth\MultiFactor\MultiFactorLoginWindow;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Models\Contracts\FilamentUser;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Alignment;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use SensitiveParameter;

/**
 * @property-read Action $registerAction
 * @property-read Schema $form
 * @property-read Schema $multiFactorChallengeForm
 */
class Login extends SimplePage
{
    use RestrictsFileUploadsToSchemaComponents;
    use WithRateLimiting;

    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    #[Locked]
    public ?string $userUndertakingMultiFactorAuthentication = null;

    #[Unexposed]
    public function mount(): void
    {
        if (Filament::auth()->check()) {
            redirect()->intended(Filament::getUrl());
        }

        $this->form->fill();
    }

    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $isSubmittingMultiFactorChallenge = $this->isSubmittingMultiFactorChallenge();

        // Submitting the multi-factor challenge is not another login attempt: it can only be
        // reached with valid credentials, and it has its own rate limit per user. Otherwise,
        // failed password attempts before the challenge would leave none for the challenge.
        if ($isSubmittingMultiFactorChallenge) {
            if ($this->isMultiFactorChallengeSubmissionRateLimited()) {
                return null;
            }
        } else {
            try {
                $this->rateLimit(5);
            } catch (TooManyRequestsException $exception) {
                $this->getRateLimitedNotification($exception)?->send();

                return null;
            }
        }

        $data = $this->form->getState();

        /** @var SessionGuard $authGuard */
        $authGuard = Filament::auth();

        $authProvider = $authGuard->getProvider(); /** @phpstan-ignore-line */
        $credentials = $this->getCredentialsFromFormData($data);
        $remember = $data['remember'] ?? false;
        $timeboxDuration = (int) config('auth.timebox_duration', 200_000);

        $user = app(Timebox::class)->call(function (Timebox $timebox) use ($authProvider, $authGuard, $credentials, $remember): Authenticatable {
            $this->fireAttemptingEvent($authGuard, $credentials, $remember);

            $user = $authProvider->retrieveByCredentials($credentials);

            if ((! $user) || (! $authProvider->validateCredentials($user, $credentials))) {
                $this->userUndertakingMultiFactorAuthentication = null;

                $this->fireFailedEvent($authGuard, $user, $credentials);
                $this->throwFailureValidationException();
            }

            // This must run before the multi-factor challenge is presented, otherwise
            // the challenge confirms that the password was valid for an account that
            // can never sign in. It must also stay inside the `Timebox`, so that the
            // failure is padded to the same duration as an invalid password.
            if (! $this->isUserAllowedToAccessPanel($user)) {
                $this->userUndertakingMultiFactorAuthentication = null;

                $this->fireFailedEvent($authGuard, $user, $credentials);
                $this->throwFailureValidationException();
            }

            $timebox->returnEarly();

            return $user;
        }, $timeboxDuration);

        $panel = Filament::getCurrentOrDefaultPanel();
        $loginWindow = $panel->getMultiFactorAuthenticationRechallengeInterval() === null
            ? null
            : app(MultiFactorLoginWindow::class);
        $loginWindowSnapshot = null;
        $isUsingLoginWindow = false;

        $needsMultiFactorChallenge = app(Timebox::class)->call(function (Timebox $timebox) use ($user, $panel, $loginWindow, &$loginWindowSnapshot, &$isUsingLoginWindow): bool {
            $userUndertakingMultiFactorAuthenticationData = $this->getUserUndertakingMultiFactorAuthenticationData();

            if (
                $userUndertakingMultiFactorAuthenticationData &&
                hash_equals($userUndertakingMultiFactorAuthenticationData['userKey'], Filament::getUserScopedAuthIdentifier($user)) &&
                $this->getUserUndertakingMultiFactorAuthentication()
            ) {
                if ($this->isMultiFactorChallengeRateLimited($user)) {
                    return true;
                }

                $loginWindowSnapshot = $loginWindow === null ? null : ($userUndertakingMultiFactorAuthenticationData['loginWindowSnapshot'] ?? null);

                if (($loginWindowSnapshot !== null) && ! hash_equals($loginWindowSnapshot, $loginWindow->snapshot($panel, $user) ?? '')) {
                    $this->userUndertakingMultiFactorAuthentication = null;
                    $this->throwFailureValidationException();
                }

                $this->cacheSchema('multiFactorChallengeForm', null);
                $this->multiFactorChallengeForm->validate();

                return false;
            }

            $this->userUndertakingMultiFactorAuthentication = null;

            $multiFactorChallenge = $this->getMultiFactorChallenge();

            if ($multiFactorAuthenticationProvider = $multiFactorChallenge->getFirstEnabledProvider($user)) {
                $loginWindowSnapshot = $loginWindow?->snapshot($panel, $user);

                if (($loginWindowSnapshot !== null) && $loginWindow->permitsLogin($panel, $user, $loginWindowSnapshot)) {
                    $isUsingLoginWindow = true;

                    return false;
                }

                $this->userUndertakingMultiFactorAuthentication = encrypt([
                    'identifier' => $user->getAuthIdentifier(),
                    'userKey' => Filament::getUserScopedAuthIdentifier($user),
                    'passwordKey' => $this->getUserUndertakingMultiFactorAuthenticationPasswordKey($user),
                    'loginDataHash' => $this->getMultiFactorChallengeLoginDataHash(),
                    ...($loginWindowSnapshot === null ? [] : ['loginWindowSnapshot' => $loginWindowSnapshot]),
                ]);

                $multiFactorChallenge->beforeChallenge($user, $multiFactorAuthenticationProvider);
            }

            if (filled($this->userUndertakingMultiFactorAuthentication)) {
                $this->cacheSchema('multiFactorChallengeForm', null);
                $this->multiFactorChallengeForm->fill();

                return true;
            }

            if (Filament::getMultiFactorAuthenticationProviders() === []) {
                $timebox->returnEarly();
            }

            return false;
        }, $timeboxDuration);

        if ($needsMultiFactorChallenge) {
            return null;
        }

        $userScopedAuthIdentifier = Filament::getUserScopedAuthIdentifier($user);
        $multiFactorChallengePasswordKey = $this->getUserUndertakingMultiFactorAuthenticationData()['passwordKey'] ?? null;

        // Credentials are deliberately validated again after the multi-factor challenge so that
        // password and panel access changes made during the challenge are observed before login.
        // The corresponding second `Attempting` event is intentional.
        if (! $authGuard->attemptWhen(
            $credentials,
            fn (Authenticatable $user): bool => hash_equals($userScopedAuthIdentifier, Filament::getUserScopedAuthIdentifier($user))
                && $this->isUserAllowedToAccessPanel($user)
                && (($multiFactorChallengePasswordKey === null) || hash_equals($multiFactorChallengePasswordKey, $this->getUserUndertakingMultiFactorAuthenticationPasswordKey($user)))
                && (($loginWindow === null) || ($loginWindowSnapshot === null) || ($isUsingLoginWindow
                    ? $loginWindow->permitsLogin($panel, $user, $loginWindowSnapshot)
                    : hash_equals($loginWindowSnapshot, $loginWindow->snapshot($panel, $user) ?? ''))),
            $remember,
        )) {
            $this->throwFailureValidationException();
        }

        session()->regenerate();

        if ($loginWindowSnapshot !== null) {
            $loginWindow?->record($panel, $user, $loginWindowSnapshot, now());
        }

        return app(LoginResponse::class);
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        if (! ($user instanceof FilamentUser)) {
            return true;
        }

        return $user->canAccessPanel(Filament::getCurrentOrDefaultPanel());
    }

    protected function isSubmittingMultiFactorChallenge(): bool
    {
        $loginDataHash = $this->getUserUndertakingMultiFactorAuthenticationData()['loginDataHash'] ?? null;

        return is_string($loginDataHash) && hash_equals($loginDataHash, $this->getMultiFactorChallengeLoginDataHash());
    }

    protected function getMultiFactorChallengeLoginDataHash(): string
    {
        return hash('sha256', serialize(Arr::except($this->data ?? [], ['multiFactor'])));
    }

    protected function isMultiFactorChallengeSubmissionRateLimited(): bool
    {
        $multiFactorChallenge = $this->getMultiFactorChallenge();
        $rateLimiterKey = 'filament:auth:multi_factor_challenge_submission:rate_limit:' . hash('sha256', (string) $this->userUndertakingMultiFactorAuthentication);

        if (RateLimiter::tooManyAttempts($rateLimiterKey, $multiFactorChallenge->getMaxRateLimiterAttempts())) {
            $this->getRateLimitedNotification(new TooManyRequestsException(
                static::class,
                'authenticate',
                request()->ip(),
                RateLimiter::availableIn($rateLimiterKey),
            ))?->send();

            return true;
        }

        RateLimiter::hit($rateLimiterKey);

        return false;
    }

    protected function getMultiFactorChallenge(): MultiFactorChallenge
    {
        return MultiFactorChallenge::make();
    }

    protected function isMultiFactorChallengeRateLimited(Authenticatable $user): bool
    {
        $multiFactorChallenge = $this->getMultiFactorChallenge();

        if ($multiFactorChallenge->isRateLimited($user)) {
            $this->getRateLimitedNotification(new TooManyRequestsException(
                static::class,
                'authenticate',
                request()->ip(),
                $multiFactorChallenge->getRateLimiterAvailableInSeconds($user),
            ))?->send();

            return true;
        }

        $multiFactorChallenge->hitRateLimiter($user);

        return false;
    }

    protected function getRateLimitedNotification(TooManyRequestsException $exception): ?Notification
    {
        return Notification::make()
            ->title(__('filament-panels::auth/pages/login.notifications.throttled.title', [
                'seconds' => $exception->secondsUntilAvailable,
                'minutes' => $exception->minutesUntilAvailable,
            ]))
            ->body(array_key_exists('body', __('filament-panels::auth/pages/login.notifications.throttled') ?: []) ? __('filament-panels::auth/pages/login.notifications.throttled.body', [
                'seconds' => $exception->secondsUntilAvailable,
                'minutes' => $exception->minutesUntilAvailable,
            ]) : null)
            ->danger();
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    protected function fireAttemptingEvent(Guard $guard, #[SensitiveParameter] array $credentials, bool $remember): void
    {
        event(app(Attempting::class, ['guard' => property_exists($guard, 'name') ? $guard->name : '', 'credentials' => $credentials, 'remember' => $remember]));
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    protected function fireFailedEvent(Guard $guard, ?Authenticatable $user, #[SensitiveParameter] array $credentials): void
    {
        event(app(Failed::class, ['guard' => property_exists($guard, 'name') ? $guard->name : '', 'user' => $user, 'credentials' => $credentials]));
    }

    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages([
            'data.email' => __('filament-panels::auth/pages/login.messages.failed'),
        ]);
    }

    #[Unexposed]
    public function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('data');
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getEmailFormComponent(),
                $this->getPasswordFormComponent(),
                $this->getRememberFormComponent(),
            ]);
    }

    #[Unexposed]
    public function defaultMultiFactorChallengeForm(Schema $schema): Schema
    {
        return $schema
            ->components(function (): array {
                $user = $this->getUserUndertakingMultiFactorAuthentication();

                if (! $user) {
                    return [];
                }

                return [
                    ...Arr::wrap($this->getMultiFactorProviderFormComponent()),
                    ...$this->getMultiFactorChallenge()->getChallengeFormComponents($user),
                ];
            })
            ->statePath('data.multiFactor');
    }

    protected function getUserUndertakingMultiFactorAuthentication(): ?Authenticatable
    {
        $data = $this->getUserUndertakingMultiFactorAuthenticationData();

        if (! $data) {
            return null;
        }

        $authProvider = Filament::auth()->getProvider(); /** @phpstan-ignore-line */
        $user = $authProvider->retrieveById($data['identifier']);

        if (
            (! $user)
            || (! hash_equals($data['userKey'], Filament::getUserScopedAuthIdentifier($user)))
            || (! hash_equals($data['passwordKey'], $this->getUserUndertakingMultiFactorAuthenticationPasswordKey($user)))
            || (! $this->isUserAllowedToAccessPanel($user))
        ) {
            return null;
        }

        return $user;
    }

    protected function getUserUndertakingMultiFactorAuthenticationPasswordKey(Authenticatable $user): string
    {
        return hash('sha256', (string) $user->getAuthPassword());
    }

    /**
     * @return array{identifier: mixed, userKey: string, passwordKey: string, loginDataHash?: string, loginWindowSnapshot?: string} | null
     */
    protected function getUserUndertakingMultiFactorAuthenticationData(): ?array
    {
        if (blank($this->userUndertakingMultiFactorAuthentication)) {
            return null;
        }

        $data = decrypt($this->userUndertakingMultiFactorAuthentication);

        if (
            (! is_array($data))
            || (! array_key_exists('identifier', $data))
            || (! is_string($data['userKey'] ?? null))
            || (! is_string($data['passwordKey'] ?? null))
            || (isset($data['loginWindowSnapshot']) && ! is_string($data['loginWindowSnapshot']))
        ) {
            return null;
        }

        return $data;
    }

    #[Unexposed]
    public function multiFactorChallengeForm(Schema $schema): Schema
    {
        return $schema;
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')
            ->label(__('filament-panels::auth/pages/login.form.email.label'))
            ->email()
            ->required()
            ->autocomplete()
            ->autofocus();
    }

    protected function getPasswordFormComponent(): Component
    {
        return TextInput::make('password')
            ->label(__('filament-panels::auth/pages/login.form.password.label'))
            ->hint(filament()->hasPasswordReset() ? new HtmlString(Blade::render('<x-filament::link :href="filament()->getRequestPasswordResetUrl()" tabindex="-1"> {{ __(\'filament-panels::auth/pages/login.actions.request_password_reset.label\') }}</x-filament::link>')) : null)
            ->password()
            ->revealable(filament()->arePasswordsRevealable())
            ->autocomplete('current-password')
            ->required()
            ->string();
    }

    protected function getRememberFormComponent(): Component
    {
        return Checkbox::make('remember')
            ->label(__('filament-panels::auth/pages/login.form.remember.label'));
    }

    protected function getMultiFactorProviderFormComponent(): ?Component
    {
        $user = $this->getUserUndertakingMultiFactorAuthentication();

        if (! $user) {
            return null;
        }

        return $this->getMultiFactorChallenge()->getProviderPickerFormComponent($user);
    }

    #[Unexposed]
    public function registerAction(): Action
    {
        return Action::make('register')
            ->link()
            ->label(__('filament-panels::auth/pages/login.actions.register.label'))
            ->url(filament()->getRegistrationUrl());
    }

    #[Unexposed]
    public function getTitle(): string | Htmlable
    {
        return __('filament-panels::auth/pages/login.title');
    }

    #[Unexposed]
    public function getHeading(): string | Htmlable | null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return __('filament-panels::auth/pages/login.multi_factor.heading');
        }

        return __('filament-panels::auth/pages/login.heading');
    }

    /**
     * @return array<Action | ActionGroup>
     */
    protected function getFormActions(): array
    {
        return [
            $this->getAuthenticateFormAction(),
        ];
    }

    protected function getAuthenticateFormAction(): Action
    {
        return Action::make('authenticate')
            ->label(__('filament-panels::auth/pages/login.form.actions.authenticate.label'))
            ->submit('authenticate');
    }

    /**
     * @return array<Action | ActionGroup>
     */
    protected function getMultiFactorChallengeFormActions(): array
    {
        return [
            $this->getMultiFactorAuthenticateFormAction(),
        ];
    }

    protected function getMultiFactorAuthenticateFormAction(): Action
    {
        return Action::make('authenticate')
            ->label(__('filament-panels::auth/pages/login.multi_factor.form.actions.authenticate.label'))
            ->submit('authenticate');
    }

    protected function hasFullWidthFormActions(): bool
    {
        return true;
    }

    protected function hasFullWidthMultiFactorChallengeFormActions(): bool
    {
        return $this->hasFullWidthFormActions();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        return [
            'email' => $data['email'],
            'password' => $data['password'],
        ];
    }

    #[Unexposed]
    public function getSubheading(): string | Htmlable | null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return __('filament-panels::auth/pages/login.multi_factor.subheading');
        }

        if (! filament()->hasRegistration()) {
            return null;
        }

        return new HtmlString(__('filament-panels::auth/pages/login.actions.register.before') . ' ' . $this->registerAction->toHtml());
    }

    #[Unexposed]
    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE),
                $this->getFormContentComponent(),
                $this->getMultiFactorChallengeFormContentComponent(),
                RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER),
            ]);
    }

    #[Unexposed]
    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('authenticate')
            ->footer([
                Actions::make($this->getFormActions())
                    ->alignment($this->getFormActionsAlignment())
                    ->fullWidth($this->hasFullWidthFormActions())
                    ->key('form-actions'),
            ])
            ->visible(fn (): bool => blank($this->userUndertakingMultiFactorAuthentication));
    }

    #[Unexposed]
    public function getMultiFactorChallengeFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('multiFactorChallengeForm')])
            ->id('multiFactorChallengeForm')
            ->livewireSubmitHandler('authenticate')
            ->footer([
                Actions::make($this->getMultiFactorChallengeFormActions())
                    ->alignment($this->getMultiFactorChallengeFormActionsAlignment())
                    ->fullWidth($this->hasFullWidthMultiFactorChallengeFormActions()),
            ])
            ->visible(fn (): bool => filled($this->userUndertakingMultiFactorAuthentication));
    }

    #[Unexposed]
    public function getMultiFactorChallengeFormActionsAlignment(): string | Alignment
    {
        return $this->getFormActionsAlignment();
    }
}

<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\Authentication;
use Filament\Auth\Pages\AuthPage;
use Filament\Auth\Pages\EmailVerification\EmailVerificationPrompt;
use Filament\Auth\Pages\Login;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Filament\Auth\Pages\Register;
use Filament\Context;
use Filament\Forms\Components\TextInput;
use Filament\Http\AuthenticatePanel;
use Filament\Http\MethodController;
use Filament\Localization;
use Filament\Panel;
use Filament\Schema;
use Filament\Subject\SubjectScope;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

trait HasAuth
{
    /** @var array<string, AuthPage | class-string<AuthPage>> */
    protected array $authPages = [];

    protected bool | Closure | null $canAccessPanel = null;

    protected bool | Closure $isEmailVerificationRequired = false;

    protected bool | Closure $arePasswordsRevealable = true;

    protected ?Action $logoutAction = null;

    /** @var (Closure(Action): (Action | null | void)) | null */
    protected ?Closure $modifyLogoutActionUsing = null;

    /** @param (Closure(Action): (Action | null | void)) | null $callback */
    public function logoutAction(?Closure $callback): static
    {
        $this->modifyLogoutActionUsing = $callback;

        return $this;
    }

    protected function makeLogoutAction(): Action
    {
        $action = Action::make('logout')
            ->label(static fn (): string => Localization::get('filament-panels::layout.actions.logout.label'))
            ->color('gray')
            ->url($this->authUrl('logout'))
            ->postToUrl();

        if ($this->modifyLogoutActionUsing !== null) {
            $result = ($this->modifyLogoutActionUsing)($action);

            if ($result instanceof Action) {
                return $result;
            }
        }

        return $action;
    }

    /** @param Login | class-string<Login> | bool | null $action */
    public function login(Login | string | bool | null $action = Login::class): static
    {
        $this->setAuthPage('login', $action === true ? Login::class : $action);

        return $this;
    }

    /** @param Register | class-string<Register> | bool | null $action */
    public function registration(Register | string | bool | null $action = Register::class): static
    {
        $this->setAuthPage('register', $action === true ? Register::class : $action);

        return $this;
    }

    /**
     * @param  RequestPasswordReset | class-string<RequestPasswordReset> | bool | null  $requestAction
     * @param  ResetPassword | class-string<ResetPassword>  $resetAction
     */
    public function passwordReset(RequestPasswordReset | string | bool | null $requestAction = RequestPasswordReset::class, ResetPassword | string $resetAction = ResetPassword::class): static
    {
        $this->setAuthPage('forgotPassword', $requestAction === true ? RequestPasswordReset::class : $requestAction);
        $this->setAuthPage('resetPassword', $requestAction ? $resetAction : null);

        return $this;
    }

    /** @param EmailVerificationPrompt | class-string<EmailVerificationPrompt> | bool | null $promptAction */
    public function emailVerification(EmailVerificationPrompt | string | bool | null $promptAction = EmailVerificationPrompt::class, bool | Closure $isRequired = true): static
    {
        $this->setAuthPage('verifyEmail', $promptAction === true ? EmailVerificationPrompt::class : $promptAction);

        return $this->requiresEmailVerification($isRequired);
    }

    public function requiresEmailVerification(bool | Closure $condition = true): static
    {
        $this->isEmailVerificationRequired = $condition;

        return $this;
    }

    public function isEmailVerificationRequired(?Authenticatable $user = null): bool
    {
        if (! $this->hasEmailVerification()) {
            return false;
        }

        $context = app(Context::class);
        $user ??= Context::currentUser();

        if ($user instanceof Authenticatable) {
            $context = $context->withSubjectScope(new SubjectScope($user::class, $user));
        }

        return $context->evaluateBoolean($this->isEmailVerificationRequired, parameters: ['user' => $user]);
    }

    public function revealablePasswords(bool | Closure $condition = true): static
    {
        $this->arePasswordsRevealable = $condition;

        return $this;
    }

    public function arePasswordsRevealable(?Context $context = null, ?TextInput $component = null): bool
    {
        return ($context ?? app(Context::class))->evaluateBoolean($this->arePasswordsRevealable, $component);
    }

    /** @param AuthPage | class-string<AuthPage> | false | null $page */
    protected function setAuthPage(string $screen, AuthPage | string | false | null $page): void
    {
        if ($page === false || $page === null) {
            unset($this->authPages[$screen]);

            return;
        }

        $this->authPages[$screen] = $page;
    }

    protected function resolveAuthPage(string $screen): AuthPage
    {
        $page = $this->authPages[$screen];

        if (is_string($page)) {
            $page = app($page, ['panel' => $this]);
        }

        return $page->forPanel($this);
    }

    public function canAccessPanel(bool | Closure $condition): static
    {
        $this->canAccessPanel = $condition;

        return $this;
    }

    /** @internal */
    public function hasAccessCheck(): bool
    {
        return $this->canAccessPanel !== null;
    }

    /** @internal */
    public function allowsAccess(Authenticatable $user): bool
    {
        return value($this->canAccessPanel, $user) === true;
    }

    public function hasEmailVerification(): bool
    {
        return isset($this->authPages['verifyEmail']);
    }

    public function getLoginUrl(): ?string
    {
        return isset($this->authPages['login']) ? $this->authUrl('login') : null;
    }

    public function getRegistrationUrl(): ?string
    {
        return isset($this->authPages['register']) ? $this->authUrl('register') : null;
    }

    public function getRequestPasswordResetUrl(): ?string
    {
        return isset($this->authPages['forgotPassword']) ? $this->authUrl('forgotPassword') : null;
    }

    protected function authPath(string $screen): string
    {
        return match ($screen) {
            'forgotPassword' => 'password-reset/request',
            'resetPassword' => 'password-reset/reset',
            'verifyEmail' => 'email-verification/prompt',
            'setup' => $this->multiFactorAuthenticationRoutePrefix . '/' . $this->setUpRequiredMultiFactorAuthenticationRouteSlug,
            'challenge' => $this->multiFactorAuthenticationRoutePrefix . '/challenge',
            default => $screen,
        };
    }

    /** @return array<string, bool> */
    protected function validateAuth(): array
    {
        $this->validateMultiFactorAuthentication();

        if (! isset($this->authPages['login'])) {
            if (array_diff(array_keys($this->authPages), ['verifyEmail', 'setup', 'challenge']) !== [] || $this->modifyLogoutActionUsing !== null) {
                throw new LogicException("Panel [{$this->id}] needs `login()` to use `registration()`, `passwordReset()` or `logoutAction()`.");
            }

            if ($this->authPages === [] && $this->isMultiFactorAuthenticationRequired === false) {
                return [];
            }
        }

        if ($this->canAccessPanel === null) {
            throw new LogicException("Panel [{$this->id}] needs an explicit `canAccessPanel()` decision when using `login()`, `emailVerification()` or multi-factor authentication.");
        }

        $guard = Auth::getDefaultDriver();
        $provider = config()->string("auth.guards.{$guard}.provider");

        if ($this->hasEmailVerification() && ! is_a(config()->string("auth.providers.{$provider}.model"), MustVerifyEmail::class, true)) {
            throw new LogicException("Panel [{$this->id}] needs a user model implementing `MustVerifyEmail` to use `emailVerification()`.");
        }

        if (isset($this->authPages['resetPassword'])) {
            $broker = config()->string('auth.defaults.passwords');

            if (config("auth.passwords.{$broker}.provider") !== $provider) {
                throw new LogicException("Panel [{$this->id}] needs the default password broker and session guard to use the same user provider.");
            }
        }

        $slugs = [];

        if (isset($this->authPages['login'])) {
            $this->logoutAction = $this->makeLogoutAction();
            Schema::validate([$this->logoutAction]);

            if (! $this->logoutAction->isUrlAction()) {
                throw new LogicException("Panel [{$this->id}] needs a URL action without a modal for `logoutAction()`.");
            }

            $slugs['logout'] = true;
        }

        foreach (array_keys($this->authPages) as $screen) {
            $this->resolveAuthPage($screen)->validate();

            if (isset($slugs[$this->authPath($screen)])) {
                throw new LogicException("Duplicate authentication path [{$this->authPath($screen)}].");
            }
            $slugs[$this->authPath($screen)] = true;
        }

        return $slugs;
    }

    protected function registerAuthRoutes(): void
    {
        foreach (array_keys($this->authPages) as $screen) {
            $path = $this->authPath($screen);
            $middleware = in_array($screen, ['verifyEmail', 'setup'], true) ? [AuthenticatePanel::class] : [];

            Route::get($path, static fn (Request $request): Response | RedirectResponse => Panel::fromRequest($request)->renderAuth($request, $screen))
                ->middleware($middleware)
                ->defaults('filamentPanel', $this->id)
                ->defaults('screen', $screen)
                ->name($screen);

            Route::post($path, static fn (Request $request): HttpResponse => Panel::fromRequest($request)->submitAuth($request, $screen))
                ->middleware([...$middleware, 'throttle:filament-auth'])
                ->defaults('filamentPanel', $this->id)
                ->defaults('screen', $screen)
                ->name($screen . '.submit');
        }

        if ($this->hasEmailVerification()) {
            Route::get('email-verification/verify/{id}/{hash}', static function (EmailVerificationRequest $request): RedirectResponse {
                $request->fulfill();

                return Panel::fromRequest($request)->redirectAfterLogin($request);
            })
                ->middleware(['signed', AuthenticatePanel::class])
                ->defaults('filamentPanel', $this->id)
                ->name('verify');
        }

        if (! isset($this->authPages['login'])) {
            return;
        }

        Route::post('logout', static function (Request $request): RedirectResponse {
            abort_if($request->user() === null, 401);
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Inertia::clearHistory();

            return redirect(Panel::fromRequest($request)->authUrl('login'));
        })
            ->defaults('filamentPanel', $this->id)
            ->name('logout');
    }

    /** @internal */
    public function authUrl(string $screen): string
    {
        return rtrim($this->path, '/') . '/' . $this->authPath($screen);
    }

    /** @internal */
    public function renderAuth(Request $request, string $screen): Response | RedirectResponse
    {
        $user = $request->user();

        if ($screen === 'challenge') {
            abort_unless(Authentication::forRequest($request)->requiredScreen() === 'challenge', 403);
        } elseif ($screen !== 'setup' && $user instanceof Authenticatable && ($screen !== 'verifyEmail' || ($user instanceof MustVerifyEmail && $user->hasVerifiedEmail()))) {
            abort_unless($this->allowsAccess($user), 403);

            return $this->redirectAfterLogin($request);
        }

        $page = $this->resolveAuthPage($screen);
        $page->getAccessAuthorizationResponse()->authorize();

        return $this->renderPage($request, $page, $this->authUrl($screen), $this->getProps(null, showActions: $user !== null));
    }

    /** @internal */
    public function submitAuth(Request $request, string $screen): HttpResponse
    {
        if (in_array($screen, ['setup', 'challenge'], true)) {
            abort_unless(Authentication::forRequest($request)->requiredScreen() === $screen, 403);
            $page = $this->resolveAuthPage($screen);
            $page->getAccessAuthorizationResponse()->authorize();

            return app(MethodController::class)->handle($request, $page) ?? abort(400);
        }

        abort_if($screen !== 'verifyEmail' && $request->user() !== null, 403);

        if ($screen === 'verifyEmail' && ($user = $request->user()) instanceof MustVerifyEmail && $user->hasVerifiedEmail()) {
            return $this->redirectAfterLogin($request);
        }

        $page = $this->resolveAuthPage($screen);
        $page->getAccessAuthorizationResponse()->authorize();

        if ($response = app(MethodController::class)->handle($request, $page, 'form')) {
            return $response;
        }

        if (in_array($screen, ['login', 'register'], true) && ($user = $request->user()) instanceof Authenticatable) {
            abort_unless($this->allowsAccess($user), 403);

            $verification = $screen === 'login' ? $request->session()->pull("filament.{$this->id}.verification") : null;

            return is_string($verification) ? redirect($verification) : $this->redirectAfterLogin($request);
        }

        return redirect($this->authUrl($screen === 'resetPassword' ? 'login' : $screen));
    }

    /** @internal */
    public function redirectAfterLogin(Request $request, ?Authenticatable $user = null): RedirectResponse
    {
        $user ??= Context::currentUser();

        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail() && $this->isEmailVerificationRequired($user)) {
            return redirect($this->authUrl('verifyEmail'));
        }

        if ($user instanceof Authenticatable && ($screen = new Authentication($this, $request, $user)->requiredScreen())) {
            return redirect($this->authUrl($screen));
        }

        $intended = $request->session()->pull("filament.{$this->id}.intended");

        return redirect(is_string($intended) ? $intended : $this->path);
    }
}

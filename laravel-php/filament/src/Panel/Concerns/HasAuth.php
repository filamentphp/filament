<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Auth\Pages\AuthPage;
use Filament\Auth\Pages\EmailVerification\EmailVerificationPrompt;
use Filament\Auth\Pages\Login;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Filament\Auth\Pages\Register;
use Filament\Context;
use Filament\Http\AuthController;
use Filament\Http\AuthenticatePanel;
use Filament\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

trait HasAuth
{
    /** @var array<string, class-string<AuthPage>> */
    protected array $authPages = [];

    protected bool | Closure | null $canAccessPanel = null;

    /** @param class-string<Login> | bool | null $action */
    public function login(string | bool | null $action = Login::class): static
    {
        $this->setAuthPage('login', $action === true ? Login::class : $action);

        return $this;
    }

    /** @param class-string<Register> | bool | null $action */
    public function registration(string | bool | null $action = Register::class): static
    {
        $this->setAuthPage('register', $action === true ? Register::class : $action);

        return $this;
    }

    /**
     * @param  class-string<RequestPasswordReset> | bool | null  $requestAction
     * @param  class-string<ResetPassword>  $resetAction
     */
    public function passwordReset(string | bool | null $requestAction = RequestPasswordReset::class, string $resetAction = ResetPassword::class): static
    {
        $this->setAuthPage('forgotPassword', $requestAction === true ? RequestPasswordReset::class : $requestAction);
        $this->setAuthPage('resetPassword', $requestAction ? $resetAction : null);

        return $this;
    }

    /** @param class-string<EmailVerificationPrompt> | bool | null $promptAction */
    public function emailVerification(string | bool | null $promptAction = EmailVerificationPrompt::class): static
    {
        $this->setAuthPage('verifyEmail', $promptAction === true ? EmailVerificationPrompt::class : $promptAction);

        return $this;
    }

    /** @param class-string<AuthPage> | false | null $page */
    protected function setAuthPage(string $screen, string | false | null $page): void
    {
        if (is_string($page)) {
            $this->authPages[$screen] = $page;
        } else {
            unset($this->authPages[$screen]);
        }
    }

    public function canAccessPanel(bool | Closure $condition): static
    {
        $this->canAccessPanel = $condition;

        return $this;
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
            default => $screen,
        };
    }

    /** @return array<string, bool> */
    protected function validateAuth(): array
    {
        if (! isset($this->authPages['login'])) {
            if ($this->canAccessPanel !== null || $this->authPages !== []) {
                throw new LogicException("Panel [{$this->id}] needs `login()` to use `canAccessPanel()` or the built-in account pages.");
            }

            return [];
        }

        if ($this->canAccessPanel === null) {
            throw new LogicException("Panel [{$this->id}] needs an explicit `canAccessPanel()` decision when using `login()`.");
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

        $slugs = ['logout' => true];

        foreach ($this->authPages as $screen => $page) {
            Schema::validate(app($page, ['panel' => $this])->getContent());
            $slugs[$this->authPath($screen)] = true;
        }

        return $slugs;
    }

    protected function registerAuthRoutes(): void
    {
        foreach (array_keys($this->authPages) as $screen) {
            $path = $this->authPath($screen);
            $middleware = $screen === 'verifyEmail' ? [AuthenticatePanel::class] : [];

            Route::get($path, [AuthController::class, 'show'])
                ->middleware($middleware)
                ->defaults('filamentPanel', $this->id)
                ->defaults('screen', $screen)
                ->name($screen);

            Route::post($path, [AuthController::class, $screen])
                ->middleware([...$middleware, 'throttle:filament-auth'])
                ->defaults('filamentPanel', $this->id)
                ->name($screen . '.submit');
        }

        Route::post('logout', [AuthController::class, 'logout'])
            ->defaults('filamentPanel', $this->id)
            ->name('logout');

        if ($this->hasEmailVerification()) {
            Route::get('email-verification/verify/{id}/{hash}', [AuthController::class, 'verify'])
                ->middleware(['signed', AuthenticatePanel::class])
                ->defaults('filamentPanel', $this->id)
                ->name('verify');
        }
    }

    /** @internal */
    public function authUrl(string $screen): string
    {
        return rtrim($this->path, '/') . '/' . $this->authPath($screen);
    }

    /** @internal */
    public function renderAuth(Request $request, string $screen): Response
    {
        $page = app($this->authPages[$screen], ['panel' => $this]);
        $content = $page->getContent();
        $status = $request->session()->get("filament.{$this->id}.status");

        return Inertia::render('filament/Auth', [
            'panel' => [
                'id' => $this->id,
                'path' => $this->path,
                'brandName' => $this->getBrandName(),
                'navigation' => [],
                ...($screen === 'verifyEmail' ? ['logoutUrl' => $this->authUrl('logout')] : []),
            ],
            'authPage' => [
                'screen' => $screen,
                'title' => $page->getTitle(),
                'schema' => Schema::render($content, app(Context::class, ['request' => $request])),
                ...$content->getLayoutProps(),
                'submitUrl' => $this->authUrl($screen),
                ...($screen === 'resetPassword' ? ['token' => $request->string('token')->toString()] : []),
                ...($status === null ? [] : ['status' => $status]),
            ],
        ])->withViewData('filament', [
            'theme' => $this->viteTheme,
            'page' => 'node_modules/@filament-hq/ui/react/pages/auth.tsx',
        ]);
    }

    /** @internal */
    public function redirectAfterLogin(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($this->hasEmailVerification() && $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            return redirect($this->authUrl('verifyEmail'));
        }

        $intended = $request->session()->pull("filament.{$this->id}.intended");

        return redirect(is_string($intended) ? $intended : $this->path);
    }
}

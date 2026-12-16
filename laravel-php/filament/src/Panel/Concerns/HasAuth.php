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
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Http\AuthenticatePanel;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\ResolvedComponent;
use Filament\Schemas\Tree;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

trait HasAuth
{
    /** @var array<string, class-string<AuthPage>> */
    protected array $authPages = [];

    protected bool | Closure | null $canAccessPanel = null;

    protected bool | Closure $isEmailVerificationRequired = false;

    protected bool | Closure $arePasswordsRevealable = true;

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
    public function emailVerification(string | bool | null $promptAction = EmailVerificationPrompt::class, bool | Closure $isRequired = true): static
    {
        $this->setAuthPage('verifyEmail', $promptAction === true ? EmailVerificationPrompt::class : $promptAction);

        return $this->requiresEmailVerification($isRequired);
    }

    public function requiresEmailVerification(bool | Closure $condition = true): static
    {
        $this->isEmailVerificationRequired = $condition;

        return $this;
    }

    public function isEmailVerificationRequired(): bool
    {
        return $this->hasEmailVerification() && app(Context::class)->evaluateBoolean($this->isEmailVerificationRequired, parameters: ['user' => Auth::user()]);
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
            app($page, ['panel' => $this])->validate();
            $slugs[$this->authPath($screen)] = true;
        }

        return $slugs;
    }

    protected function registerAuthRoutes(): void
    {
        foreach (array_keys($this->authPages) as $screen) {
            $path = $this->authPath($screen);
            $middleware = $screen === 'verifyEmail' ? [AuthenticatePanel::class] : [];

            Route::get($path, static fn (Request $request): Response | RedirectResponse => Panel::fromRequest($request)->renderAuth($request, $screen))
                ->middleware($middleware)
                ->defaults('filamentPanel', $this->id)
                ->defaults('screen', $screen)
                ->name($screen);

            Route::post($path, static fn (Request $request): RedirectResponse => Panel::fromRequest($request)->submitAuth($request, $screen))
                ->middleware([...$middleware, 'throttle:filament-auth'])
                ->defaults('filamentPanel', $this->id)
                ->defaults('screen', $screen)
                ->name($screen . '.submit');
        }

        Route::post('logout', static function (Request $request): RedirectResponse {
            abort_if(Auth::guest(), 401);
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Inertia::clearHistory();

            return redirect(Panel::fromRequest($request)->authUrl('login'));
        })
            ->defaults('filamentPanel', $this->id)
            ->name('logout');

        if ($this->hasEmailVerification()) {
            Route::get('email-verification/verify/{id}/{hash}', static function (EmailVerificationRequest $request): RedirectResponse {
                $request->fulfill();

                return Panel::fromRequest($request)->redirectAfterLogin($request);
            })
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

    private function authTree(Schema $content, Context $context): Tree
    {
        $tree = new Tree($content, $context, $context->state);

        foreach ($tree->entries as $entry) {
            if ($entry->component instanceof Form && $entry->component->getPersistence() !== null) {
                throw new LogicException('Use `submitUsing()` instead of model persistence on an account form.');
            }
        }

        return $tree;
    }

    /** @internal */
    public function renderAuth(Request $request, string $screen): Response | RedirectResponse
    {
        $user = Auth::user();

        if ($user && ($screen !== 'verifyEmail' || ($user instanceof MustVerifyEmail && $user->hasVerifiedEmail()))) {
            abort_unless($this->allowsAccess($user), 403);

            return $this->redirectAfterLogin($request);
        }

        $page = app($this->authPages[$screen], ['panel' => $this]);
        $content = $page->getContent();
        $context = app(Context::class, ['request' => $request]);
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
                'schema' => $this->authTree($content, $context)->render($context, $context->state),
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
    public function submitAuth(Request $request, string $screen): RedirectResponse
    {
        abort_if($screen !== 'verifyEmail' && Auth::check(), 403);

        if ($screen === 'verifyEmail' && ($user = $request->user()) instanceof MustVerifyEmail && $user->hasVerifiedEmail()) {
            return $this->redirectAfterLogin($request);
        }

        try {
            $page = app($this->authPages[$screen], ['panel' => $this]);
            $context = app(Context::class, ['request' => $request]);
            $tree = $this->authTree($page->getContent(), $context);
            $forms = array_filter($tree->entries, static fn (ResolvedComponent $entry): bool => $entry->component instanceof Form && ! $entry->isHidden($context, $context->state));

            abort_unless(count($forms) === 1, 404);
            [$entry] = array_values($forms);
            abort_if($entry->isDisabled($context, $context->state), 403);

            /** @var Form $form */
            $form = $entry->component;

            // As for component methods, preserve JSON field values before Laravel's trimming and null conversion.
            $input = $request->isJson() ? json_decode($request->getContent(), associative: true, depth: 65) : $request->request->all();

            if (! is_array($input)) {
                abort(400);
            }

            $form->submitOnce($context, $entry->key, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));
        } catch (ValidationException $exception) {
            if ($request->expectsJson() || $exception->getResponse() !== null) {
                throw $exception;
            }

            // Laravel's default redirect would flash custom credential fields into the session.
            return back()->withErrors($exception->errors(), $exception->errorBag);
        }

        if (in_array($screen, ['login', 'register'], true) && ($user = Auth::user())) {
            abort_unless($this->allowsAccess($user), 403);

            $verification = $screen === 'login' ? $request->session()->pull("filament.{$this->id}.verification") : null;

            return is_string($verification) ? redirect($verification) : $this->redirectAfterLogin($request);
        }

        return redirect($this->authUrl($screen === 'resetPassword' ? 'login' : $screen));
    }

    /** @internal */
    public function redirectAfterLogin(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail() && $this->isEmailVerificationRequired()) {
            return redirect($this->authUrl('verifyEmail'));
        }

        $intended = $request->session()->pull("filament.{$this->id}.intended");

        return redirect(is_string($intended) ? $intended : $this->path);
    }
}

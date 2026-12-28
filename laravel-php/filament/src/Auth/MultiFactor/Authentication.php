<?php

namespace Filament\Auth\MultiFactor;

use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\Contracts\EmailCodeProvider;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Localization;
use Filament\Notifications\Notification;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** @internal */
class Authentication
{
    private readonly string $key;

    /** @var array{app?: AppAuthentication, email?: EmailAuthentication} */
    private array $providers;

    /** @var array<string, bool> */
    private array $enabled;

    public function __construct(
        private readonly Panel $panel,
        private readonly Request $request,
        private Authenticatable $user,
    ) {
        $this->key = "filament.{$panel->getId()}.multiFactor";
        $this->resolveMethods();
    }

    private function resolveMethods(): void
    {
        $user = $this->user;
        $this->providers = $this->panel->getMultiFactorAuthenticationProviders($user);
        $this->enabled = [
            'app' => AppAuthentication::isEnabled($user),
            'email' => app()->bound(EmailCodeProvider::class) && app(EmailCodeProvider::class)->isEnabled($user),
        ];
    }

    private function fingerprint(bool $includePending = false): string
    {
        return hash('sha256', serialize([
            $this->request->session()->getId(), $this->user::class, $this->user->getAuthIdentifier(), $this->user->getAuthPassword(),
            $this->user->email ?? null, ($includePending || $this->enabled['app']) ? ($this->user->two_factor_secret ?? null) : null, $this->enabled,
        ]));
    }

    private function accepts(string $method): bool
    {
        if ($method === 'recovery') {
            return $this->enabled['app'] && ($this->providers['app'] ?? null)?->isRecoverable();
        }

        return isset($this->providers[$method]) && $this->enabled[$method];
    }

    private function canDisable(string $id): bool
    {
        $other = $id === 'app' ? 'email' : 'app';

        return $this->enabled[$id] && (! $this->enabled[$other] || $this->accepts($other));
    }

    public function requiredScreen(): ?string
    {
        if (! in_array(true, $this->enabled, true)) {
            if (! $this->panel->isMultiFactorAuthenticationRequired($this->user)) {
                return null;
            }

            if ($this->providers === [] || $this->panel->getSetUpRequiredMultiFactorAuthenticationUrl($this->user) === null) {
                throw new AuthorizationException;
            }

            return 'setup';
        }

        if (! $this->accepts('app') && ! $this->accepts('email')) {
            throw new AuthorizationException;
        }

        /** @var array{fingerprint: string, method: string}|null $proof */
        $proof = $this->request->session()->get('filament.multiFactorProof');

        if ($this->request->user() && ($proof['fingerprint'] ?? null) === $this->fingerprint() && $this->accepts($proof['method'])) {
            return null;
        }

        return 'challenge';
    }

    public function startChallenge(bool $remember): void
    {
        $this->request->session()->regenerate(true);
        $this->request->session()->put($this->key . '.login', [
            'id' => $this->user->getAuthIdentifier(), 'remember' => $remember,
            'fingerprint' => $this->fingerprint(), 'expires' => now()->addMinutes(5)->timestamp,
        ]);
    }

    public static function forRequest(Request $request): self
    {
        $panel = Panel::fromRequest($request);
        $user = $request->user();
        /** @var array{expires: int, id: int|string, fingerprint: string}|null $login */
        $login = $request->session()->get("filament.{$panel->getId()}.multiFactor.login");

        if (! $user instanceof Authenticatable) {
            if (! $login || $login['expires'] <= now()->timestamp) {
                abort(401);
            }
            /** @var SessionGuard $guard */
            $guard = Auth::guard();
            $user = $guard->getProvider()->retrieveById($login['id']) ?? abort(401);
        }

        abort_unless($panel->allowsAccess($user), 403);
        $authentication = new self($panel, $request, $user);
        abort_if(! $request->user() && ($login['fingerprint'] ?? null) !== $authentication->fingerprint(), 401);

        return $authentication;
    }

    /** @return array<string, mixed> */
    public function props(string $mode): array
    {
        $methods = [];

        foreach ($this->providers as $id => $provider) {
            if ($mode === 'challenge' && ! $this->enabled[$id]) {
                continue;
            }

            $methods[] = [
                'id' => $id,
                'enabled' => $this->enabled[$id],
                ...($mode === 'profile' && $this->enabled[$id] && ! $this->canDisable($id) ? ['canDisable' => false] : []),
            ];
        }

        usort($methods, static fn (array $first, array $second): int => $second['enabled'] <=> $first['enabled']);
        $app = $this->providers['app'] ?? null;

        return [
            'mode' => $mode, 'providers' => $methods,
            'recoverable' => $app?->isRecoverable() ?? false,
            'regenerableRecoveryCodes' => $app?->canRegenerateRecoveryCodes() ?? false,
            'revealablePasswords' => $this->panel->arePasswordsRevealable(),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function authenticate(string $mode, array $arguments): array
    {
        $user = $this->user;
        $limit = 'filament:multi-factor:' . $user::class . ':' . serialize($user->getAuthIdentifier());
        abort_if(RateLimiter::tooManyAttempts($limit, 6), 429);
        RateLimiter::hit($limit);

        if (! $user instanceof Model) {
            return $this->handle($mode, $arguments);
        }

        return $user->getConnection()->transaction(function () use ($user, $mode, $arguments): array {
            // @phpstan-ignore filament.directQuery (Lock the account before tenant selection to serialize recovery code consumption.)
            $query = $user->newQuery()->whereKey($user->getKey());
            $query->lockForUpdate();
            $account = $query->first();

            if (! $account instanceof Authenticatable || ! $this->panel->allowsAccess($account)) {
                abort(403);
            }
            $current = new self($this->panel, $this->request, $account);
            abort_unless($this->fingerprint(true) === $current->fingerprint(true), 403);

            return $current->handle($mode, $arguments);
        });
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handle(string $mode, array $arguments): array
    {
        $operation = $arguments['operation'] ?? null;
        $id = $arguments['provider'] ?? null;
        $code = $arguments['code'] ?? null;
        $session = $this->request->session();
        $setupKey = $this->key . '.setup';
        /** @var array{expires: int, provider: string, fingerprint: string}|null $setup */
        $setup = $session->get($setupKey);
        $pending = $setup && $setup['expires'] > now()->timestamp && $setup['provider'] === $id && $setup['fingerprint'] === $this->fingerprint(true);
        abort_unless(($this->requiredScreen() ?? 'profile') === $mode, 403);

        if (! is_string($id)) {
            abort(422);
        }

        if ($operation === 'send' || $operation === 'resend') {
            abort_unless($id === 'email' && isset($this->providers['email']) && ($this->enabled['email'] || ($operation === 'resend' && $pending)), 403);
            $this->sendEmailCode($operation === 'resend');

            return [];
        }

        if ($mode === 'challenge') {
            abort_unless($operation === 'challenge', 403);
            $this->verify($id, $code);

            if (! $this->request->user()) {
                /** @var array{remember: bool} $login */
                $login = $session->pull($this->key . '.login');
                Auth::login($this->user, $login['remember']);
            }

            $this->rememberProof($id);
            $verification = $session->pull("filament.{$this->panel->getId()}.verification");

            return ['redirectUrl' => is_string($verification) ? $verification : $this->panel->redirectAfterLogin($this->request)->getTargetUrl()];
        }

        abort_unless($this->request->user() instanceof Authenticatable, 403);
        $this->ensureEmailVerified();

        if ($operation === 'confirm') {
            $provider = $this->providers[$id] ?? abort(403);
            abort_unless($pending && ! $this->enabled[$id], 403);
            $code = $this->code($code);

            if ($provider instanceof AppAuthentication) {
                try {
                    $provider->confirm($this->user, $code);
                } catch (ValidationException) {
                    throw $this->invalidCode();
                }
            } else {
                $email = $provider->getProvider();

                if (! $email->verify($this->user, $code)) {
                    throw $this->invalidCode();
                }

                $this->reloadUser();
                $this->ensureEmailVerified();
                abort_unless(isset($this->providers['email']) && ($setup['fingerprint'] ?? null) === $this->fingerprint(true), 403);
                $email->enable($this->user);
            }

            $this->reloadUser();
            $this->ensureEmailVerified();
            $provider = $this->providers[$id] ?? abort(403);
            abort_unless($this->enabled[$id], 403);
            $session->forget($setupKey);
            $this->rememberProof($id);

            return [
                ...($provider instanceof AppAuthentication && $provider->isRecoverable() ? ['recoveryCodes' => $provider->recoveryCodes($this->user)] : []),
                ...($mode === 'setup' ? ['redirectUrl' => $this->panel->redirectAfterLogin($this->request, $this->user)->getTargetUrl()] : []),
            ];
        }

        $provider = $this->managementProvider($id, $operation);

        if (in_array(true, $this->enabled, true)) {
            $this->verify($arguments['proof'] ?? null, $code);
            $this->ensureEmailVerified();
            $provider = $this->managementProvider($id, $operation);
        } else {
            Validator::make($arguments, ['password' => ['bail', 'required', 'string', 'current_password']], [
                'password.current_password' => Localization::get('filament-panels::auth/validation.current_password'),
            ], ['password' => Localization::get('filament-panels::auth/multi-factor/app/actions/set-up.modal.form.password.validation_attribute')])->validate();
        }

        if ($operation === 'begin') {
            $result = [];

            if ($provider instanceof AppAuthentication) {
                $result = $provider->begin($this->user);
            } else {
                $this->sendEmailCode();
            }
            $session->put($setupKey, ['provider' => $id, 'fingerprint' => $this->fingerprint(true), 'expires' => now()->addMinutes(5)->timestamp]);

            return $result;
        }

        if ($operation === 'disable') {
            ($provider instanceof AppAuthentication ? $provider : $provider->getProvider())->disable($this->user);

            if ($provider instanceof EmailAuthentication) {
                $this->reloadUser();
            }
            $this->enabled[$id] = false;
            $session->forget($setupKey);
            $screen = $this->requiredScreen();

            return $screen === null ? [] : ['redirectUrl' => $this->panel->authUrl($screen)];
        }

        if (! $provider instanceof AppAuthentication) {
            abort(403);
        }

        return ['recoveryCodes' => $provider->recoveryCodes($this->user, regenerate: true)];
    }

    private function managementProvider(string $id, mixed $operation): AppAuthentication | EmailAuthentication
    {
        $provider = $this->providers[$id] ?? abort(403);
        abort_unless(match ($operation) {
            'begin' => ! $this->enabled[$id],
            'disable' => $this->canDisable($id),
            'regenerate' => $this->accepts('recovery') && $provider instanceof AppAuthentication && $provider->canRegenerateRecoveryCodes(),
            default => false,
        }, 403);

        return $provider;
    }

    private function ensureEmailVerified(): void
    {
        if ($this->panel->isEmailVerificationRequired($this->user)) {
            abort_unless($this->user instanceof MustVerifyEmail && $this->user->hasVerifiedEmail(), 403);
        }
    }

    private function reloadUser(): void
    {
        /** @var SessionGuard $guard */
        $guard = Auth::guard();
        $this->user = $guard->getProvider()->retrieveById($this->user->getAuthIdentifier()) ?? abort(403);
        abort_unless($this->panel->allowsAccess($this->user), 403);
        $this->resolveMethods();
    }

    private function sendEmailCode(bool $resend = false): void
    {
        ($this->providers['email'] ?? abort(403))->getProvider()->send($this->user);
        Notification::make()->title(Localization::get($resend
            ? 'filament-panels::auth/multi-factor/email/provider.login_form.code.actions.resend.notifications.resent.title'
            : 'filament-panels::auth/multi-factor/email/provider.login_form.code.notifications.sent.title'))->success()->send();
    }

    private function rememberProof(string $method): void
    {
        $this->request->session()->put('filament.multiFactorProof', ['method' => $method, 'fingerprint' => $this->fingerprint()]);
    }

    private function code(mixed $code, bool $recovery = false): string
    {
        $field = $recovery ? 'recovery_code' : 'code';
        /** @var array{code: string} $data */
        $data = Validator::make(['code' => $code], ['code' => ['required', 'string']], [
            'code.required' => Localization::get("filament-panels::auth/multi-factor/app/provider.login_form.{$field}.messages.required"),
        ], ['code' => Localization::get("filament-panels::auth/multi-factor/app/provider.login_form.{$field}.validation_attribute")])->validate();

        return trim($data['code']);
    }

    private function invalidCode(bool $recovery = false): ValidationException
    {
        $field = $recovery ? 'recovery_code' : 'code';

        return ValidationException::withMessages(['code' => Localization::get("filament-panels::auth/multi-factor/app/provider.login_form.{$field}.messages.invalid")]);
    }

    private function verify(mixed $method, mixed $code): void
    {
        if (! is_string($method)) {
            abort(403);
        }

        $id = $method === 'recovery' ? 'app' : $method;

        if (! isset($this->providers[$id]) || ! $this->enabled[$id]) {
            abort(403);
        }
        $fingerprint = $this->fingerprint();
        $provider = $this->providers[$id];
        $code = $this->code($code, $method === 'recovery');
        $valid = $provider instanceof AppAuthentication
            ? $provider->verify($this->user, $code, $method === 'recovery')
            : $provider->getProvider()->verify($this->user, $code);

        if (! $valid) {
            throw $this->invalidCode($method === 'recovery');
        }

        $this->reloadUser();
        abort_unless($fingerprint === $this->fingerprint() && $this->accepts($method), 403);
    }
}

<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Auth\MultiFactor\Pages\MultiFactorChallenge;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication;
use Filament\Context;
use Filament\Subject\SubjectScope;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use LogicException;

trait HasMultiFactorAuthentication
{
    /** @var array<AppAuthentication | EmailAuthentication> | AppAuthentication | EmailAuthentication | Closure */
    protected array | AppAuthentication | EmailAuthentication | Closure $multiFactorAuthenticationProviders = [];

    protected bool | Closure $isMultiFactorAuthenticationRequired = false;

    protected string $multiFactorAuthenticationRoutePrefix = 'multi-factor-authentication';

    protected string $setUpRequiredMultiFactorAuthenticationRouteSlug = 'set-up';

    /**
     * @param  array<AppAuthentication | EmailAuthentication> | AppAuthentication | EmailAuthentication | Closure  $providers
     * @param  SetUpRequiredMultiFactorAuthentication | class-string<SetUpRequiredMultiFactorAuthentication> | null  $setUpRequiredAction
     * @param  MultiFactorChallenge | class-string<MultiFactorChallenge>  $challengeAction
     */
    public function multiFactorAuthentication(array | AppAuthentication | EmailAuthentication | Closure $providers, SetUpRequiredMultiFactorAuthentication | string | null $setUpRequiredAction = SetUpRequiredMultiFactorAuthentication::class, bool | Closure $isRequired = false, MultiFactorChallenge | string $challengeAction = MultiFactorChallenge::class): static
    {
        $this->multiFactorAuthenticationProviders = $providers;
        $this->setAuthPage('setup', $providers === [] ? null : $setUpRequiredAction);
        $this->setAuthPage('challenge', $providers === [] ? null : $challengeAction);

        return $this->requiresMultiFactorAuthentication($isRequired);
    }

    public function requiresMultiFactorAuthentication(bool | Closure $condition = true): static
    {
        $this->isMultiFactorAuthenticationRequired = $condition;

        return $this;
    }

    public function isMultiFactorAuthenticationRequired(?Authenticatable $user = null): bool
    {
        $user ??= Context::currentUser();
        $context = app(Context::class);

        if ($user !== null) {
            $context = $context->withSubjectScope(new SubjectScope($user::class, $user));
        }

        return $context->evaluateBoolean($this->isMultiFactorAuthenticationRequired, parameters: ['user' => $user]);
    }

    public function hasMultiFactorAuthentication(?Authenticatable $user = null): bool
    {
        return $this->getMultiFactorAuthenticationProviders($user) !== [];
    }

    /** @internal */
    public function hasMultiFactorAuthenticationPages(): bool
    {
        return isset($this->authPages['challenge']);
    }

    /** @return array{app?: AppAuthentication, email?: EmailAuthentication} */
    public function getMultiFactorAuthenticationProviders(?Authenticatable $user = null): array
    {
        $providers = $this->multiFactorAuthenticationProviders;

        if ($providers instanceof Closure) {
            $user ??= Context::currentUser() ?? abort(403);
            $providers = app(Context::class)->withSubjectScope(new SubjectScope($user::class, $user))->evaluate($providers, parameters: ['user' => $user]);
        }

        $result = [];

        foreach (is_array($providers) ? $providers : [$providers] as $provider) {
            if ($provider instanceof AppAuthentication) {
                $guard = Auth::getDefaultDriver();
                $name = config()->string("auth.guards.{$guard}.provider");
                $provider->validate($user !== null ? $user::class : config()->string("auth.providers.{$name}.model"));
                $result['app'] = $provider;
            } elseif ($provider instanceof EmailAuthentication) {
                $provider->getProvider();
                $result['email'] = $provider;
            } else {
                throw new LogicException('Expected an `AppAuthentication` or `EmailAuthentication` provider.');
            }
        }

        return $result;
    }

    protected function validateMultiFactorAuthentication(): void
    {
        if ($this->isMultiFactorAuthenticationRequired === true && ! isset($this->authPages['setup'])) {
            throw new LogicException('Required multi-factor authentication needs a provider and a setup page.');
        }

        if (! $this->multiFactorAuthenticationProviders instanceof Closure) {
            $this->getMultiFactorAuthenticationProviders();
        }
    }

    public function multiFactorAuthenticationRoutePrefix(string $prefix): static
    {
        $this->multiFactorAuthenticationRoutePrefix = trim($prefix, '/');

        return $this;
    }

    public function setUpRequiredMultiFactorAuthenticationRouteSlug(string $slug): static
    {
        $this->setUpRequiredMultiFactorAuthenticationRouteSlug = trim($slug, '/');

        return $this;
    }

    public function getSetUpRequiredMultiFactorAuthenticationUrl(?Authenticatable $user = null): ?string
    {
        return isset($this->authPages['setup']) && $this->hasMultiFactorAuthentication($user) ? $this->authUrl('setup') : null;
    }
}

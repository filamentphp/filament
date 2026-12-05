<?php

namespace Filament\Auth\MultiFactor;

use Filament\Auth\MultiFactor\Contracts\HasBeforeChallengeHook;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;

class MultiFactorChallenge
{
    protected int $maxRateLimiterAttempts = 5;

    public static function make(): static
    {
        return app(static::class);
    }

    /**
     * @return array<string, MultiFactorAuthenticationProvider>
     */
    public function getEnabledProviders(Authenticatable $user): array
    {
        return array_filter(
            Filament::getMultiFactorAuthenticationProviders(),
            static fn (MultiFactorAuthenticationProvider $provider): bool => $provider->isEnabled($user),
        );
    }

    public function getFirstEnabledProvider(Authenticatable $user): ?MultiFactorAuthenticationProvider
    {
        foreach (Filament::getMultiFactorAuthenticationProviders() as $provider) {
            if ($provider->isEnabled($user)) {
                return $provider;
            }
        }

        return null;
    }

    public function hasEnabledProviders(Authenticatable $user): bool
    {
        return (bool) $this->getFirstEnabledProvider($user);
    }

    public function beforeChallenge(Authenticatable $user, ?MultiFactorAuthenticationProvider $provider = null): void
    {
        $provider ??= $this->getFirstEnabledProvider($user);

        if (! ($provider instanceof HasBeforeChallengeHook)) {
            return;
        }

        $provider->beforeChallenge($user);
    }

    /**
     * @return array<Component>
     */
    public function getFormComponents(Authenticatable $user): array
    {
        $enabledProviders = $this->getEnabledProviders($user);

        return [
            ...Arr::wrap($this->getProviderPickerFormComponentForEnabledProviders($user, $enabledProviders)),
            ...$this->getChallengeFormComponentsForEnabledProviders($user, $enabledProviders),
        ];
    }

    /**
     * @deprecated Use `getFormComponents()` instead.
     *
     * @return array<Component>
     */
    public function getSchemaComponents(Authenticatable $user): array
    {
        return $this->getFormComponents($user);
    }

    /**
     * The component that lets the user choose which of their enabled providers to
     * be challenged with. Returns `null` when there is nothing to choose between.
     */
    public function getProviderPickerFormComponent(Authenticatable $user): ?Component
    {
        return $this->getProviderPickerFormComponentForEnabledProviders($user, $this->getEnabledProviders($user));
    }

    /**
     * @deprecated Use `getProviderPickerFormComponent()` instead.
     */
    public function getProviderPickerSchemaComponent(Authenticatable $user): ?Component
    {
        return $this->getProviderPickerFormComponent($user);
    }

    /**
     * @param  array<string, MultiFactorAuthenticationProvider>  $enabledProviders
     */
    protected function getProviderPickerFormComponentForEnabledProviders(Authenticatable $user, array $enabledProviders): ?Component
    {
        if (count($enabledProviders) <= 1) {
            return null;
        }

        return Section::make()
            ->compact()
            ->secondary()
            ->schema(fn (Section $section): array => [
                Radio::make('provider')
                    ->label(__('filament-panels::auth/pages/login.multi_factor.form.provider.label'))
                    ->options(array_map(
                        fn (MultiFactorAuthenticationProvider $provider): string => $provider->getLoginFormLabel(),
                        $enabledProviders,
                    ))
                    ->live()
                    ->afterStateUpdated(function (?string $state) use ($enabledProviders, $section, $user): void {
                        $provider = $enabledProviders[$state] ?? null;

                        if (! $provider) {
                            return;
                        }

                        $providerChallengeFormComponent = $section
                            ->getRootContainer()
                            ->getComponent($provider->getId(), withActions: false, withHidden: true);

                        if (! ($providerChallengeFormComponent instanceof Group)) {
                            throw new LogicException("The multi-factor challenge form component for provider [{$provider->getId()}] could not be found in the root schema.");
                        }

                        $providerChallengeFormComponent
                            ->getChildSchema()
                            ->fill();

                        $this->beforeChallenge($user, $provider);
                    })
                    ->default(array_key_first($enabledProviders))
                    ->required()
                    ->markAsRequired(false),
            ]);
    }

    /**
     * @return array<Component>
     */
    public function getChallengeFormComponents(Authenticatable $user): array
    {
        return $this->getChallengeFormComponentsForEnabledProviders($user, $this->getEnabledProviders($user));
    }

    /**
     * @deprecated Use `getChallengeFormComponents()` instead.
     *
     * @return array<Component>
     */
    public function getChallengeSchemaComponents(Authenticatable $user): array
    {
        return $this->getChallengeFormComponents($user);
    }

    /**
     * @param  array<string, MultiFactorAuthenticationProvider>  $enabledProviders
     * @return array<string, Component>
     */
    protected function getChallengeFormComponentsForEnabledProviders(Authenticatable $user, array $enabledProviders): array
    {
        return collect($enabledProviders)
            ->map(fn (MultiFactorAuthenticationProvider $provider): Component => Group::make($provider->getChallengeFormComponents($user))
                ->statePath($provider->getId())
                ->when(
                    count($enabledProviders) > 1,
                    fn (Group $group) => $group->visible(static function (Get $get) use ($enabledProviders, $provider): bool {
                        // The picker's `OptionStateCast` turns integer-like provider IDs such as `'2'`
                        // into integers, so the selection is compared with the ID as a string.
                        $selectedProviderId = $get->string('provider', isNullable: true);

                        // Security: hidden challenges are not validated, so a challenge is only hidden
                        // while another enabled provider is selected. A selection that identifies no
                        // enabled provider, such as a missing picker or a tampered value, keeps every
                        // challenge visible instead of letting an empty challenge pass.
                        if (($selectedProviderId === null) || (! array_key_exists($selectedProviderId, $enabledProviders))) {
                            return true;
                        }

                        return $selectedProviderId === $provider->getId();
                    }),
                ))
            ->all();
    }

    public function isRateLimited(Authenticatable $user): bool
    {
        return RateLimiter::tooManyAttempts($this->getRateLimiterKey($user), $this->getMaxRateLimiterAttempts());
    }

    public function hitRateLimiter(Authenticatable $user): void
    {
        RateLimiter::hit($this->getRateLimiterKey($user));
    }

    public function getRateLimiterAvailableInSeconds(Authenticatable $user): int
    {
        return RateLimiter::availableIn($this->getRateLimiterKey($user));
    }

    protected function getRateLimiterKey(Authenticatable $user): string
    {
        return 'filament:auth:multi_factor_challenge:rate_limit:' . Filament::getUserScopedAuthIdentifier($user);
    }

    public function getMaxRateLimiterAttempts(): int
    {
        return $this->maxRateLimiterAttempts;
    }
}

<?php

namespace Filament\Auth\MultiFactor;

use DateTimeInterface;
use Filament\Auth\MultiFactor\Concerns\HasCacheStore;
use Filament\Auth\MultiFactor\Contracts\HasLoginWindowVersion;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Str;
use RuntimeException;

use function Filament\Support\encode_key_segments;

/**
 * Server-side state for the optional account-based, rolling login policy.
 */
class MultiFactorLoginWindow
{
    use HasCacheStore;

    private function key(Panel $panel, Authenticatable $user): string
    {
        $guard = $panel->getAuthGuard();
        $provider = config('auth.guards')[$guard]['provider'] ?? '';

        return 'filament:auth:mfa_login_window:' . hash('sha256', encode_key_segments(
            $panel->getId(),
            $guard,
            (string) $provider,
            $user::class,
            (string) $user->getAuthIdentifier(),
            $panel->getMultiFactorAuthenticationLoginWindowVersion(),
        ));
    }

    private function fingerprint(Panel $panel, Authenticatable $user): ?string
    {
        $providers = [];
        $hasEnabledProvider = false;

        foreach ($panel->getMultiFactorAuthenticationProviders() as $id => $provider) {
            if (! $provider->isEnabled($user)) {
                $providers[$id] = [$provider::class, null];

                continue;
            }

            $hasEnabledProvider = true;

            if ((! ($provider instanceof HasLoginWindowVersion)) || (($version = $provider->getLoginWindowVersion($user)) === null)) {
                return null;
            }

            $providers[$id] = [$provider::class, $version];
        }

        if (! $hasEnabledProvider) {
            return null;
        }

        return hash_hmac('sha256', serialize([$user->getAuthPassword(), $providers]), (string) config('app.key'));
    }

    private function timestamp(DateTimeInterface $time): int
    {
        return (int) $time->format('Uu');
    }

    private function revision(string $key): string
    {
        return (string) $this->getCacheRepository()->get("{$key}:revision", '');
    }

    /**
     * @internal
     */
    public function snapshot(Panel $panel, Authenticatable $user): ?string
    {
        if ($panel->getMultiFactorAuthenticationRechallengeInterval() === null) {
            return null;
        }

        $fingerprint = $this->fingerprint($panel, $user);

        if ($fingerprint === null) {
            return null;
        }

        $key = $this->key($panel, $user);

        if ($this->getCacheLock($this->getCacheRepository(), "{$key}:lock", 10) === null) {
            return null;
        }

        return hash('sha256', encode_key_segments($key, $fingerprint, $this->revision($key)));
    }

    /**
     * @internal
     */
    public function permitsLogin(Panel $panel, Authenticatable $user, string $snapshot): bool
    {
        $interval = $panel->getMultiFactorAuthenticationRechallengeInterval();

        if ($interval === null || ! hash_equals($snapshot, $this->snapshot($panel, $user) ?? '')) {
            return false;
        }

        $entry = $this->getCacheRepository()->get($this->key($panel, $user));

        if ((! is_array($entry)) || (! is_string($entry['snapshot'] ?? null)) || (! is_int($entry['lastLogin'] ?? null))) {
            return false;
        }

        $elapsed = $this->timestamp(now()) - $entry['lastLogin'];

        return hash_equals($entry['snapshot'], $snapshot) && ($elapsed >= 0) && ($elapsed <= ($interval * 1_000_000));
    }

    /**
     * @internal
     */
    public function record(Panel $panel, Authenticatable $user, string $snapshot, DateTimeInterface $successfulAt): void
    {
        $interval = $panel->getMultiFactorAuthenticationRechallengeInterval();

        if ($interval === null) {
            return;
        }

        $key = $this->key($panel, $user);
        $cache = $this->getCacheRepository();
        $lock = $this->getCacheLock($cache, "{$key}:lock", 10);

        if ($lock === null) {
            return;
        }

        $successfulAtTimestamp = $this->timestamp($successfulAt);

        try {
            $lock->block(1, function () use ($panel, $user, $snapshot, $successfulAtTimestamp, $interval, $key, $cache, $lock): void {
                if (! hash_equals($snapshot, $this->snapshot($panel, $user) ?? '')) {
                    return;
                }

                $previous = $cache->get($key);
                $lastLogin = is_array($previous) && (($previous['snapshot'] ?? null) === $snapshot) && is_int($previous['lastLogin'] ?? null)
                    ? max($successfulAtTimestamp, $previous['lastLogin'])
                    : $successfulAtTimestamp;

                // The cache TTL has whole-second precision. The timestamp
                // check enforces the actual inclusive boundary.
                $remaining = (int) ceil(($lastLogin - $this->timestamp(now())) / 1_000_000) + $interval + 1;

                if ($remaining > 0 && $lock->isOwnedByCurrentProcess()) {
                    $cache->put($key, ['snapshot' => $snapshot, 'lastLogin' => $lastLogin], $remaining);
                }
            });
        } catch (LockTimeoutException) {
            // A successful login can finish without extending the window.
        }
    }

    /**
     * Revoke all opted-in panel windows for this principal.
     */
    public function revokeForUser(Authenticatable $user): void
    {
        foreach (Filament::getPanels() as $panel) {
            if ($panel->getMultiFactorAuthenticationRechallengeInterval() !== null) {
                $this->revoke($panel, $user);
            }
        }
    }

    /**
     * Revoke this principal's window for the given panel. Call after saving any
     * credentials that are not represented by a provider's version.
     */
    public function revoke(Panel $panel, Authenticatable $user): void
    {
        $key = $this->key($panel, $user);
        $cache = $this->getCacheRepository();
        $lock = $this->getCacheLock($cache, "{$key}:lock", 10);

        if ($lock === null) {
            return;
        }

        $lock->block(1, function () use ($cache, $key): void {
            if (! $cache->forever("{$key}:revision", Str::random(40))) {
                throw new RuntimeException('Unable to revoke the multi-factor login window.');
            }

            $cache->forget($key);
        });
    }
}

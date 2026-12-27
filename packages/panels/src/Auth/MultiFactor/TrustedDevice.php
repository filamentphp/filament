<?php

namespace Filament\Auth\MultiFactor;

use Exception;
use Filament\Auth\MultiFactor\Concerns\HasCacheStore;
use Filament\Auth\MultiFactor\Contracts\HasTrustedDeviceVersion;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;

use function Filament\Support\encode_key_segments;

/**
 * Server-side, fixed-expiry trust for one browser, user and panel.
 */
class TrustedDevice
{
    use HasCacheStore;

    private function scope(Panel $panel, Authenticatable $user): string
    {
        $guard = $panel->getAuthGuard();

        return hash('sha256', encode_key_segments(
            $panel->getId(),
            $guard,
            (string) config("auth.guards.{$guard}.provider"),
            $user::class,
            (string) $user->getAuthIdentifier(),
        ));
    }

    private function revisionKey(Authenticatable $user): string
    {
        return 'filament:auth:trusted_device:revision:' . hash('sha256', encode_key_segments($user::class, (string) $user->getAuthIdentifier()));
    }

    /**
     * @internal
     */
    public function cookieName(Panel $panel, Authenticatable $user): string
    {
        return '__Host-filament-trusted-' . $this->scope($panel, $user);
    }

    private function tokenKey(Panel $panel, Authenticatable $user, string $token): string
    {
        return 'filament:auth:trusted_device:token:' . hash('sha256', encode_key_segments($this->scope($panel, $user), $token));
    }

    /**
     * @internal
     */
    public function snapshot(Panel $panel, Authenticatable $user, bool $initialize = false): ?string
    {
        if ($panel->getMultiFactorAuthenticationTrustedDeviceDuration() === null) {
            return null;
        }

        try {
            $versions = [];
            $hasEnabledProvider = false;

            foreach ($panel->getMultiFactorAuthenticationProviders() as $id => $provider) {
                if (! $provider->isEnabled($user)) {
                    $versions[$id] = [$provider::class, null];

                    continue;
                }

                $hasEnabledProvider = true;

                if ((! ($provider instanceof HasTrustedDeviceVersion)) || (($version = $provider->getTrustedDeviceVersion($user)) === null)) {
                    return null;
                }

                $versions[$id] = [$provider::class, $version];
            }

            if (! $hasEnabledProvider) {
                return null;
            }

            $cache = $this->getCacheRepository();
            $key = $this->revisionKey($user);

            $lock = $this->getCacheLock($cache, "{$key}:lock", 10);

            if ($lock === null) {
                return null;
            }

            $revision = $initialize
                ? $lock->block(1, function () use ($cache, $key): mixed {
                    $revision = $cache->get($key);

                    if (! is_string($revision)) {
                        $cache->forever($key, bin2hex(random_bytes(32)));
                        $revision = $cache->get($key);
                    }

                    return $revision;
                })
                : $cache->get($key);

            if (! is_string($revision)) {
                return null;
            }

            return hash_hmac('sha256', serialize([
                $this->scope($panel, $user),
                $panel->getMultiFactorAuthenticationTrustedDeviceDuration(),
                $user->getAuthPassword(),
                $versions,
                $revision,
            ]), (string) config('app.key'));
        } catch (Exception) {
            return null;
        }
    }

    /**
     * @internal
     */
    public function permitsLogin(Panel $panel, Authenticatable $user): bool
    {
        $snapshot = $this->snapshot($panel, $user);

        if ($snapshot === null) {
            return false;
        }

        $token = request()->cookie($this->cookieName($panel, $user));

        if ((! is_string($token)) || (! preg_match('/\A[a-f0-9]{64}\z/', $token))) {
            return false;
        }

        try {
            $entry = $this->getCacheRepository()->get($this->tokenKey($panel, $user, $token));

            return is_array($entry)
                && is_string($entry['snapshot'] ?? null)
                && is_int($entry['issuedAt'] ?? null)
                && is_int($entry['expiresAt'] ?? null)
                && hash_equals($snapshot, $entry['snapshot'])
                && (now()->getTimestamp() >= $entry['issuedAt'])
                && (now()->getTimestamp() < $entry['expiresAt']);
        } catch (Exception) {
            return false;
        }
    }

    /**
     * @internal
     */
    public function remember(Panel $panel, Authenticatable $user, string $snapshot, int $verifiedAt): void
    {
        $duration = $panel->getMultiFactorAuthenticationTrustedDeviceDuration();

        if (($duration === null) || (! hash_equals($snapshot, $this->snapshot($panel, $user) ?? ''))) {
            return;
        }

        $expiresAt = $verifiedAt + $duration;

        if (($verifiedAt > now()->getTimestamp()) || ($expiresAt <= now()->getTimestamp())) {
            return;
        }

        try {
            $token = bin2hex(random_bytes(32));

            if (! $this->getCacheRepository()->put($this->tokenKey($panel, $user, $token), [
                'snapshot' => $snapshot,
                'issuedAt' => $verifiedAt,
                'expiresAt' => $expiresAt,
            ], now()->setTimestamp($expiresAt))) {
                return;
            }

            Cookie::queue(HttpCookie::create(
                $this->cookieName($panel, $user),
                $token,
                $expiresAt,
                '/',
                null,
                true,
                true,
                false,
                HttpCookie::SAMESITE_LAX,
            ));
        } catch (Exception) {
            // A failed trust grant does not prevent the already verified login.
        }
    }

    /**
     * Revoke trusted devices for this user across panels.
     */
    public function revokeForUser(Authenticatable $user): void
    {
        $cache = $this->getCacheRepository();
        $key = $this->revisionKey($user);

        $lock = $this->getCacheLock($cache, "{$key}:lock", 10);

        if ($lock === null) {
            $cache->forget($key);

            return;
        }

        $lock->block(1, function () use ($cache, $key): void {
            $cache->forget($key);
        });
    }
}

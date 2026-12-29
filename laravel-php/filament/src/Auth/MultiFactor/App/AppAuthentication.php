<?php

namespace Filament\Auth\MultiFactor\App;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\TwoFactorAuthenticatable;
use LogicException;

class AppAuthentication
{
    protected bool $isRecoverable = false;

    protected bool $canRegenerateRecoveryCodes = true;

    public static function make(): static
    {
        return app(static::class);
    }

    public function recoverable(bool $condition = true): static
    {
        $this->isRecoverable = $condition;

        return $this;
    }

    public function isRecoverable(): bool
    {
        return $this->isRecoverable;
    }

    public function regenerableRecoveryCodes(bool $condition = true): static
    {
        $this->canRegenerateRecoveryCodes = $condition;

        return $this;
    }

    public function canRegenerateRecoveryCodes(): bool
    {
        return $this->canRegenerateRecoveryCodes;
    }

    /** @internal */
    public function validate(string $model): void
    {
        if (! class_exists(Fortify::class) || ! Fortify::confirmsTwoFactorAuthentication() || ! in_array(TwoFactorAuthenticatable::class, class_uses_recursive($model), true)) {
            throw new LogicException('App authentication requires Laravel Fortify with confirmation enabled and a user model using `TwoFactorAuthenticatable`.');
        }
    }

    /** @internal */
    public static function isEnabled(Authenticatable $user): bool
    {
        return method_exists($user, 'hasEnabledTwoFactorAuthentication') && $user->hasEnabledTwoFactorAuthentication() === true;
    }

    private function secret(Authenticatable $user): string
    {
        $encrypted = $user->two_factor_secret ?? null;
        $secret = is_string($encrypted) ? Fortify::currentEncrypter()->decrypt($encrypted) : null;

        if (! is_string($secret) || $secret === '') {
            throw new LogicException('Missing Fortify authenticator secret.');
        }

        return $secret;
    }

    /**
     * @internal
     *
     * @return array{secret: string, qrCode: string}
     */
    public function begin(Authenticatable $user): array
    {
        app(EnableTwoFactorAuthentication::class)($user, force: true);
        $image = method_exists($user, 'twoFactorQrCodeSvg') ? $user->twoFactorQrCodeSvg() : null;

        if (! is_string($image)) {
            throw new LogicException('Expected a Fortify QR code.');
        }

        return [
            'secret' => $this->secret($user),
            'qrCode' => 'data:image/svg+xml;base64,' . base64_encode($image),
        ];
    }

    /** @internal */
    public function confirm(Authenticatable $user, string $code): void
    {
        app(ConfirmTwoFactorAuthentication::class)($user, $code);
    }

    /** @internal */
    public function disable(Authenticatable $user): void
    {
        app(DisableTwoFactorAuthentication::class)($user);
    }

    /** @internal */
    public function verify(Authenticatable $user, string $code, bool $recovery): bool
    {
        if (! $recovery) {
            return app(TwoFactorAuthenticationProvider::class)->verify($this->secret($user), $code);
        }

        if ($this->isRecoverable() && method_exists($user, 'replaceRecoveryCode')) {
            foreach ($this->recoveryCodes($user) as $candidate) {
                if (hash_equals($candidate, $code)) {
                    $user->replaceRecoveryCode($candidate);

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @internal
     *
     * @return list<string>
     */
    public function recoveryCodes(Authenticatable $user, bool $regenerate = false): array
    {
        abort_unless($this->isRecoverable() && (! $regenerate || $this->canRegenerateRecoveryCodes()), 403);

        if ($regenerate) {
            app(GenerateNewRecoveryCodes::class)($user);
        }

        $codes = method_exists($user, 'recoveryCodes') ? $user->recoveryCodes() : null;

        if (! is_array($codes) || ! array_is_list($codes)) {
            throw new LogicException('Expected a list of Fortify recovery codes.');
        }

        return array_map(static fn (mixed $code): string => is_string($code) ? $code : throw new LogicException('Expected a Fortify recovery code.'), $codes);
    }
}

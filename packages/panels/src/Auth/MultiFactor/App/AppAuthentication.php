<?php

namespace Filament\Auth\MultiFactor\App;

use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Writer;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Auth\MultiFactor\App\Actions\DisableAppAuthenticationAction;
use Filament\Auth\MultiFactor\App\Actions\RegenerateAppAuthenticationRecoveryCodesAction;
use Filament\Auth\MultiFactor\App\Actions\SetUpAppAuthenticationAction;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\Concerns\HasCacheStore;
use Filament\Auth\MultiFactor\Contracts\HasTrustedDeviceVersion;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Auth\MultiFactor\TrustedDevice;
use Filament\Facades\Filament;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Cache\Lock;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;
use PragmaRX\Google2FAQRCode\Google2FA;
use SensitiveParameter;

use function Filament\Support\encode_key_segments;

class AppAuthentication implements HasTrustedDeviceVersion, MultiFactorAuthenticationProvider
{
    use HasCacheStore;

    protected bool $isRecoverable = false;

    protected bool $canRegenerateRecoveryCodes = true;

    protected int $recoveryCodeCount = 8;

    protected ?string $brandName = null;

    /**
     * Allows 8 time steps (4 minutes) before and after the current time by default.
     */
    protected int $codeWindow = 8;

    public function __construct(
        protected Google2FA $google2FA,
    ) {}

    public static function make(): static
    {
        return app(static::class);
    }

    public function getTrustedDeviceVersion(Authenticatable $user): ?string
    {
        if (! ($user instanceof HasAppAuthentication)) {
            return null;
        }

        return hash('sha256', serialize([$user->getAppAuthenticationSecret(), $this->isRecoverable()]));
    }

    public function getId(): string
    {
        return 'app';
    }

    public function getLoginFormLabel(): string
    {
        return __('filament-panels::auth/multi-factor/app/provider.login_form.label');
    }

    public function isEnabled(Authenticatable $user): bool
    {
        if (! ($user instanceof HasAppAuthentication)) {
            throw new LogicException('The user model must implement the [' . HasAppAuthentication::class . '] interface to use app authentication.');
        }

        return filled($user->getAppAuthenticationSecret());
    }

    public function getHolderName(HasAppAuthentication $user): string
    {
        return $user->getAppAuthenticationHolderName();
    }

    public function getSecret(HasAppAuthentication $user): string
    {
        $secret = $user->getAppAuthenticationSecret();

        if (blank($secret)) {
            throw new LogicException('The user does not have a app authentication secret.');
        }

        return $secret;
    }

    public function saveSecret(HasAppAuthentication $user, #[SensitiveParameter] ?string $secret): void
    {
        $user->saveAppAuthenticationSecret($secret);

        if ($user instanceof Authenticatable) {
            app(TrustedDevice::class)->revokeForUser($user);
        }
    }

    /**
     * @return array<string>
     */
    public function getRecoveryCodes(HasAppAuthenticationRecovery $user): array
    {
        $codes = $user->getAppAuthenticationRecoveryCodes();

        if (blank($codes)) {
            throw new LogicException('The user does not have any app authentication recovery codes.');
        }

        return $codes;
    }

    /**
     * @param  array<string> | null  $codes
     */
    public function saveRecoveryCodes(HasAppAuthenticationRecovery $user, #[SensitiveParameter] ?array $codes): void
    {
        if (! is_array($codes)) {
            $user->saveAppAuthenticationRecoveryCodes(null);

            return;
        }

        $user->saveAppAuthenticationRecoveryCodes(array_map(
            fn (#[SensitiveParameter] string $code): string => Hash::make($code),
            $codes,
        ));
    }

    public function generateSecret(): string
    {
        return $this->google2FA->generateSecretKey(16);
    }

    public function getCurrentCode(HasAppAuthentication $user, #[SensitiveParameter] ?string $secret = null): string
    {
        return $this->google2FA->getCurrentOtp($secret ?? $this->getSecret($user));
    }

    public function generateQrCodeDataUri(#[SensitiveParameter] string $secret): string
    {
        /** @var HasAppAuthentication $user */
        $user = Filament::auth()->user();

        $inlineQrCode = $this->google2FA->getQRCodeInline(
            $this->getBrandName(),
            $this->getHolderName($user),
            $secret,
        );

        // This is a fallback for when `bacon/bacon-qr-code` is installed but the `imagick` extension is not.
        if (
            class_exists(Writer::class)
            && class_exists(ImageRenderer::class)
            && (! extension_loaded('imagick'))
            && (! str_starts_with($inlineQrCode, 'data:'))
        ) {
            $inlineQrCode = 'data:image/svg+xml;base64,' . base64_encode($inlineQrCode);
        }

        return $inlineQrCode;
    }

    /**
     * @return array<string>
     */
    public function generateRecoveryCodes(): array
    {
        return Collection::times($this->getRecoveryCodeCount(), fn (): string => Str::random(10) . '-' . Str::random(10))->all();
    }

    public function verifyCode(#[SensitiveParameter] string $code, #[SensitiveParameter] ?string $secret = null, bool $shouldPreventCodeReuse = false): bool
    {
        /** @var HasAppAuthentication $user */
        $user = Filament::auth()->user();

        $secret ??= $this->getSecret($user);

        if (! $shouldPreventCodeReuse) {
            return $this->google2FA->verifyKey($secret, $code, $this->getCodeWindow());
        }

        // The key deliberately excludes the code itself, so that it records the timestep of the
        // last accepted code rather than a marker for one specific code. RFC 6238 requires that
        // a successful verification rejects that code and every earlier one, not just a repeat
        // of the same code.
        $cacheKey = 'filament:auth:app_authentication:code:' . hash('sha256', $secret);
        $legacyCacheKey = 'filament.app_authentication_codes.' . md5($secret);
        $cache = $this->getCacheRepository();

        $verifyCode = function (?Lock $lock, Repository $cache) use ($cacheKey, $legacyCacheKey, $code, $secret): bool {
            // Passing an initial `$lastAcceptedTimestamp` makes `verifyKeyNewer()` return the
            // matched period instead of `true`, so future codes are cached correctly.
            $lastAcceptedTimestamp = $this->getLastAcceptedCodeTimestamp($cache, $cacheKey, $legacyCacheKey);

            if ($lastAcceptedTimestamp === false) {
                return false;
            }

            $lastAcceptedTimestamp ??= $this->google2FA->getTimestamp() - $this->getCodeWindow() - 1;

            $timestamp = $this->google2FA->verifyKeyNewer($secret, $code, $lastAcceptedTimestamp, $this->getCodeWindow());

            if ($timestamp === false) {
                return false;
            }

            $lastAcceptedTimestamp = $this->getLastAcceptedCodeTimestamp($cache, $cacheKey, $legacyCacheKey);

            if (
                ($lastAcceptedTimestamp === false)
                || (($lastAcceptedTimestamp !== null) && ($timestamp <= $lastAcceptedTimestamp))
                || (($lock instanceof Lock) && (! $lock->isOwnedByCurrentProcess()))
            ) {
                return false;
            }

            // Preserve replay protection for workers still using the old key during deployment.
            return $cache->forever($legacyCacheKey, $timestamp) && $cache->forever($cacheKey, $timestamp);
        };

        return $this->executeWithCacheLock($cache, "{$cacheKey}:lock", $verifyCode);
    }

    /**
     * @internal Reads both replay-protection cache formats during rolling deployments.
     *
     * @return int | false | null The latest accepted time step, `false` for invalid cached data, or `null` if none exists.
     */
    protected function getLastAcceptedCodeTimestamp(Repository $cache, string $cacheKey, string $legacyCacheKey): int | false | null
    {
        $lastAcceptedTimestamp = null;

        foreach ([$cacheKey, $legacyCacheKey] as $key) {
            $timestamp = $cache->get($key);

            if (is_string($timestamp) && ctype_digit($timestamp)) {
                $timestamp = (int) $timestamp;
            }

            if ($timestamp === null) {
                continue;
            }

            if (! is_int($timestamp)) {
                return false;
            }

            $lastAcceptedTimestamp = ($lastAcceptedTimestamp === null) ? $timestamp : max($lastAcceptedTimestamp, $timestamp);
        }

        return $lastAcceptedTimestamp;
    }

    public function verifyRecoveryCode(#[SensitiveParameter] string $recoveryCode, ?HasAppAuthenticationRecovery $user = null): bool
    {
        $user ??= Filament::auth()->user();

        $lockKey = 'filament:auth:app_authentication:recovery_codes:' . hash(
            'sha256',
            encode_key_segments($user::class, (string) (($user instanceof Authenticatable) ? $user->getAuthIdentifier() : spl_object_id($user))),
        ) . ':lock';

        $cache = $this->getCacheRepository();
        $connection = $user->getConnection(); /** @phpstan-ignore-line */

        return $this->executeWithCacheLock($cache, $lockKey, fn (?Lock $lock): bool => $connection->transaction(function () use ($lock, $user, $recoveryCode): bool {
            $lockedUser = $user
                ->newQuery() /** @phpstan-ignore-line */
                ->whereKey($user->getKey()) /** @phpstan-ignore-line */
                ->lockForUpdate()
                ->first();

            if ($lockedUser === null) {
                return false;
            }

            // Users who set up app authentication on a panel without recovery codes have none to verify.
            if (blank($lockedUser->getAppAuthenticationRecoveryCodes())) { /** @phpstan-ignore-line */
                return false;
            }

            $remainingCodes = [];
            $isValid = false;

            foreach ($this->getRecoveryCodes($lockedUser) as $hashedRecoveryCode) { /** @phpstan-ignore-line */
                if (Hash::check($recoveryCode, $hashedRecoveryCode)) {
                    $isValid = true;

                    continue;
                }

                $remainingCodes[] = $hashedRecoveryCode;
            }

            if (! $isValid) {
                return false;
            }

            if (($lock instanceof Lock) && (! $lock->isOwnedByCurrentProcess())) {
                return false;
            }

            $lockedUser->saveAppAuthenticationRecoveryCodes($remainingCodes); /** @phpstan-ignore-line */

            return true;
        }));
    }

    /**
     * @return array<Component | Action | ActionGroup>
     */
    public function getManagementSchemaComponents(): array
    {
        $user = Filament::auth()->user();

        return [
            Actions::make($this->getActions())
                ->label(__('filament-panels::auth/multi-factor/app/provider.management_schema.actions.label'))
                ->belowContent(__('filament-panels::auth/multi-factor/app/provider.management_schema.actions.below_content'))
                ->afterLabel(fn (): Text => $this->isEnabled($user)
                    ? Text::make(__('filament-panels::auth/multi-factor/app/provider.management_schema.actions.messages.enabled'))
                        ->badge()
                        ->color('success')
                    : Text::make(__('filament-panels::auth/multi-factor/app/provider.management_schema.actions.messages.disabled'))
                        ->badge()),
        ];
    }

    /**
     * @return array<Action>
     */
    public function getActions(): array
    {
        $user = Filament::auth()->user();

        return [
            SetUpAppAuthenticationAction::make($this)
                ->hidden(fn (): bool => $this->isEnabled($user)),
            RegenerateAppAuthenticationRecoveryCodesAction::make($this)
                ->visible(fn (): bool => $this->isEnabled($user) && $this->isRecoverable() && $this->canRegenerateRecoveryCodes()),
            DisableAppAuthenticationAction::make($this)
                ->visible(fn (): bool => $this->isEnabled($user)),
        ];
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

    public function brandName(?string $brandName): static
    {
        $this->brandName = $brandName;

        return $this;
    }

    public function getBrandName(): string
    {
        return $this->brandName ?? strip_tags(Filament::getBrandName());
    }

    public function recoveryCodeCount(int $count): static
    {
        $this->recoveryCodeCount = $count;

        return $this;
    }

    public function getRecoveryCodeCount(): int
    {
        return $this->recoveryCodeCount;
    }

    public function codeWindow(int $window): static
    {
        $this->codeWindow = $window;

        return $this;
    }

    public function getCodeWindow(): int
    {
        return $this->codeWindow;
    }

    /**
     * @param  Authenticatable&HasAppAuthentication&HasAppAuthenticationRecovery  $user
     */
    public function getChallengeFormComponents(Authenticatable $user): array
    {
        $isRecoverable = $this->isRecoverable();

        return [
            OneTimeCodeInput::make('code')
                ->label(__('filament-panels::auth/multi-factor/app/provider.login_form.code.label'))
                ->submitOnCompletion()
                ->belowContent(fn (Get $get): Action => Action::make('useRecoveryCode')
                    ->label(__('filament-panels::auth/multi-factor/app/provider.login_form.code.actions.use_recovery_code.label'))
                    ->link()
                    ->action(fn (Set $set) => $set('useRecoveryCode', true))
                    ->visible(fn (): bool => $isRecoverable && (! $get('useRecoveryCode'))))
                ->validationAttribute(__('filament-panels::auth/multi-factor/app/provider.login_form.code.validation_attribute'))
                ->required(fn (Get $get): bool => (! $isRecoverable) || (! $get('useRecoveryCode')) || blank($get('recoveryCode')))
                ->dehydrated(fn (Get $get): bool => (! $isRecoverable) || (! $get('useRecoveryCode')) || blank($get('recoveryCode')))
                ->validatedWhenNotDehydrated(false)
                ->rule(function () use ($user): Closure {
                    return function (string $attribute, #[SensitiveParameter] $value, Closure $fail) use ($user): void {
                        if ($this->verifyCode($value, $this->getSecret($user), shouldPreventCodeReuse: true)) {
                            return;
                        }

                        $fail(__('filament-panels::auth/multi-factor/app/provider.login_form.code.messages.invalid'));
                    };
                }),
            TextInput::make('recoveryCode')
                ->label(__('filament-panels::auth/multi-factor/app/provider.login_form.recovery_code.label'))
                ->validationAttribute(__('filament-panels::auth/multi-factor/app/provider.login_form.recovery_code.validation_attribute'))
                ->password()
                ->revealable(Filament::arePasswordsRevealable())
                ->autocomplete('one-time-code')
                // Validate the normalized value without making the input natively required when a one-time code is used.
                ->rule('required', fn (Get $get): bool => filled($get('recoveryCode')))
                ->rule(function () use ($user): Closure {
                    return function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($user): void {
                        if (blank($value)) {
                            return;
                        }

                        if (is_string($value) && $this->verifyRecoveryCode($value, $user)) {
                            return;
                        }

                        $fail(__('filament-panels::auth/multi-factor/app/provider.login_form.recovery_code.messages.invalid'));
                    };
                })
                ->visible(fn (Get $get): bool => $isRecoverable && $get('useRecoveryCode'))
                ->live(onBlur: true),
        ];
    }
}

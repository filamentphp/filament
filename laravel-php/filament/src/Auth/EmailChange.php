<?php

namespace Filament\Auth;

use Filament\Auth\Events\EmailChangeVerified;
use Filament\Auth\Notifications\NoticeOfEmailChangeRequest;
use Filament\Auth\Notifications\VerifyEmailChange;
use Filament\Localization;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Panel;
use Filament\Persistence\SaveRejectedException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Uri;
use RuntimeException;

/** @internal */
class EmailChange
{
    // Allocate in account row lock order. Only committed edits replace the pending links.
    public function reserve(Model $user): int
    {
        $key = $this->cacheKey($user);
        $sequence = Cache::get("{$key}:sequence");
        $version = max(is_numeric($sequence) ? (int) $sequence : 0, $this->committedVersion($key)) + 1;

        if (! Cache::put("{$key}:sequence", $version, now()->addHours(2))) {
            throw new RuntimeException('Could not reserve the email change.');
        }

        return $version;
    }

    public function publish(Panel $panel, Model & Authenticatable $user, ?string $newEmail, int $version): bool
    {
        $previousEmail = $user->getOriginal('email');

        if ($newEmail === null || ! is_string($previousEmail) || $previousEmail === $newEmail) {
            return $this->replace($user, $version, []);
        }

        $verification = app(VerifyEmailChange::class, ['url' => $panel->getVerifyEmailChangeUrl($user, $newEmail)]);
        $query = Uri::of($verification->url)->query();
        $signature = (string) $query->string('signature');
        $notice = app(NoticeOfEmailChangeRequest::class, [
            'newEmail' => $newEmail,
            'blockVerificationUrl' => $panel->getBlockEmailChangeVerificationUrl($user, $newEmail, $signature),
        ]);

        if ($user instanceof HasLocalePreference && ($locale = $user->preferredLocale()) !== null) {
            $notice->locale($locale);
            $verification->locale($locale);
        }

        // Resolve both routes before queueing. Only a display name may follow the user to the new address.
        $originalRecipient = method_exists($user, 'routeNotificationFor') ? $user->routeNotificationFor('mail', $notice) : $previousEmail;
        $recipient = method_exists($user, 'routeNotificationFor') ? $user->routeNotificationFor('mail', $verification) : null;
        $newRecipient = is_array($recipient) && isset($recipient[$previousEmail]) ? [$newEmail => $recipient[$previousEmail]] : $newEmail;

        $pending = ['panel' => $panel->getId(), 'signature' => $signature, 'previousEmail' => $previousEmail];

        if (! $this->replace($user, $version, $pending)) {
            return false;
        }

        Notification::route('mail', $originalRecipient)->notify($notice);
        Notification::route('mail', $newRecipient)->notify($verification);

        return true;
    }

    private function committedVersion(string $key): int
    {
        $change = Cache::get($key);

        return is_array($change) && is_int($change['version'] ?? null) ? $change['version'] : 0;
    }

    /** @param array<string, string> $pending */
    private function replace(Model $user, int $version, array $pending): bool
    {
        $key = $this->cacheKey($user);

        return Cache::lock("{$key}:lock", 60)->block(5, function () use ($key, $version, $pending, $user): bool {
            if ($this->committedVersion($key) >= $version) {
                return false;
            }

            // @phpstan-ignore filament.directQuery (Recheck this account after commit in case another edit changed its email.)
            $current = $user->fresh()?->getOriginal('email') === $user->getOriginal('email');
            $expires = now()->addMinutes(max(60, config()->integer('auth.verification.expire', 60)));

            if (! Cache::put($key, ['version' => $version, ...($current ? $pending : [])], $expires)) {
                throw new RuntimeException('Could not store the pending email change.');
            }

            return $current;
        }) === true;
    }

    public function __invoke(Request $request): RedirectResponse
    {
        $panel = Panel::fromRequest($request);
        $user = $request->user();
        $email = $request->route('email');

        if (! $user instanceof Model || ! $user instanceof Authenticatable || ! is_string($email)) {
            abort(403);
        }

        $id = $user->getKey();
        abort_unless((is_int($id) || is_string($id)) && (string) $id === $request->route('id'), 403);

        try {
            $newEmail = Crypt::decryptString($email);
        } catch (DecryptException) {
            abort(403);
        }

        $block = $request->route('screen') === 'block-verification';
        $signature = $request->query($block ? 'verificationSignature' : 'signature');
        $key = $this->cacheKey($user);

        $result = Cache::lock("{$key}:lock", 60)->get(function () use ($key, $signature, $panel, $user, $newEmail, $block): EmailChangeVerified | FilamentNotification | null {
            $pending = Cache::get($key);

            if (! is_array($pending) || ($pending['panel'] ?? null) !== $panel->getId() || $pending['signature'] !== $signature) {
                return null;
            }

            if (! is_string($pending['previousEmail']) || ! Cache::put($key, ['version' => $pending['version']], now()->addHour())) {
                return null;
            }

            return $this->fulfill($panel, $user, $pending['previousEmail'], $newEmail, $block);
        });

        if ($result instanceof EmailChangeVerified) {
            Auth::setUser($result->getUser());
            $user->getConnection()->afterCommit(static fn () => event($result));
            $result = FilamentNotification::make()
                ->title(Localization::get('filament-panels::auth/http/controllers/email-change-verification-controller.notifications.verified.title'))
                ->body(Localization::get('filament-panels::auth/http/controllers/email-change-verification-controller.notifications.verified.body', ['email' => $newEmail]))
                ->success();
        }

        ($result instanceof FilamentNotification ? $result : $this->getStaleNotification())->send();

        return redirect((string) $panel->getProfileUrl());
    }

    private function fulfill(Panel $panel, Model & Authenticatable $user, string $previousEmail, string $newEmail, bool $block): EmailChangeVerified | FilamentNotification
    {
        try {
            return $user->getConnection()->transaction(function () use ($panel, $user, $previousEmail, $newEmail, $block): EmailChangeVerified | FilamentNotification {
                // @phpstan-ignore filament.directQuery (Lock the authenticated account on its own connection outside tenant routes.)
                $query = $user->newQuery()->whereKey($user->getKey());
                $query->lockForUpdate();
                $account = $query->first() ?? abort(403);

                // Access callbacks may also read the authenticated user from the request.
                Auth::setUser($account);
                abort_unless($panel->allowsAccess($account) && $panel->hasEmailChangeVerification($account), 403);
                abort_if($panel->isEmailVerificationRequired($account) && (! $account instanceof MustVerifyEmail || ! $account->hasVerifiedEmail()), 403);

                if ($account->getOriginal('email') !== $previousEmail || $previousEmail === $newEmail) {
                    return $this->getStaleNotification();
                }

                if ($block) {
                    return FilamentNotification::make()
                        ->title(Localization::get('filament-panels::auth/http/controllers/block-email-change-verification-controller.notifications.blocked.title'))
                        ->body(Localization::get('filament-panels::auth/http/controllers/block-email-change-verification-controller.notifications.blocked.body', ['email' => $newEmail]))
                        ->success()
                        ->persistent();
                }

                if ($this->isEmailTaken($account, $newEmail)) {
                    return $this->getUnavailableNotification();
                }

                // A veto must not leave the authenticated user holding unsaved attributes.
                $updated = clone $account;
                $updated->setAttribute('email', $newEmail);

                if (! $updated->save() || $updated->getOriginal('email') !== $newEmail) {
                    throw new SaveRejectedException;
                }

                $canVerify = $updated instanceof MustVerifyEmail || (array_key_exists('email_verified_at', $updated->getAttributes()) && method_exists($updated, 'markEmailAsVerified'));

                if ($canVerify && ! $updated->markEmailAsVerified()) {
                    throw new SaveRejectedException;
                }

                // @phpstan-ignore filament.directQuery (Verify the persisted address and verification status of the locked account.)
                $updated->refresh();

                if ($updated->getOriginal('email') !== $newEmail || ($updated instanceof MustVerifyEmail && ! $updated->hasVerifiedEmail())) {
                    throw new SaveRejectedException;
                }

                return new EmailChangeVerified($updated, $previousEmail);
            });
        } catch (SaveRejectedException) {
            return FilamentNotification::make()
                ->title(Localization::get('filament-panels::auth/http/controllers/email-change-verification-controller.notifications.rejected.title'))
                ->body(Localization::get('filament-panels::auth/http/controllers/email-change-verification-controller.notifications.rejected.body'))
                ->danger();
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isEmailTaken($user, $newEmail)) {
                throw $exception;
            }

            return $this->getUnavailableNotification();
        }
    }

    private function getStaleNotification(): FilamentNotification
    {
        return FilamentNotification::make()
            ->title(Localization::get('filament-panels::auth/http/controllers/email-change-verification-controller.notifications.stale.title'))
            ->danger();
    }

    private function getUnavailableNotification(): FilamentNotification
    {
        return FilamentNotification::make()
            ->title(Localization::get('filament-panels::auth/http/controllers/email-change-verification-controller.notifications.unavailable.title'))
            ->body(Localization::get('filament-panels::auth/http/controllers/email-change-verification-controller.notifications.unavailable.body'))
            ->danger();
    }

    private function isEmailTaken(Model $user, string $email): bool
    {
        // @phpstan-ignore filament.directQuery (An address must be unique across all accounts, including those hidden by model scopes.)
        return $user->newQueryWithoutScopes()->whereKeyNot($user->getKey())->where('email', $email)->useWritePdo()->exists();
    }

    private function cacheKey(Model $user): string
    {
        return 'filament:auth:email_change:' . hash('sha256', serialize([$user->getConnection()->getName(), $user->getTable(), $user->getKey()]));
    }
}

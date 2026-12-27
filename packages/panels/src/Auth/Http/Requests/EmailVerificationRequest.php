<?php

namespace Filament\Auth\Http\Requests;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\EmailVerificationRequest as BaseEmailVerificationRequest;

class EmailVerificationRequest extends BaseEmailVerificationRequest
{
    public function fulfill(): void
    {
        $user = $this->user();

        if (! $user instanceof Model) {
            parent::fulfill();

            return;
        }

        /** @var Model & MustVerifyEmail $user */
        $wasEmailVerified = $user->getConnection()->transaction(function () use ($user): bool {
            // The user was loaded when the request started, so lock and reload them, and check the link against
            // their current email address. Otherwise, an email address saved by another request since then
            // could be marked as verified.
            $lockedUser = $user->newModelQuery()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedUser) {
                throw new AuthorizationException;
            }

            $user->setRawAttributes($lockedUser->getAttributes(), sync: true);

            if (! $this->authorize()) {
                throw new AuthorizationException;
            }

            if ($user->hasVerifiedEmail()) {
                return false;
            }

            $user->markEmailAsVerified();

            return true;
        });

        if ($wasEmailVerified) {
            event(new Verified($user));
        }
    }
}

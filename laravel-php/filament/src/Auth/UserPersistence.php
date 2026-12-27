<?php

namespace Filament\Auth;

use Filament\Context;
use Filament\Forms\FormState;
use Filament\History\Change;
use Filament\Localization;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\SaveRejectedException;
use Filament\Schemas\Tree;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/** @internal */
class UserPersistence extends ModelPersistence
{
    public function save(Context $context, FormState $source, Tree $tree, array $submitted, ?Change $change = null): void
    {
        try {
            parent::save($context, $source, $tree, $submitted, $change);
        } catch (SaveRejectedException) {
            abort(403);
        } catch (UniqueConstraintViolationException $exception) {
            // Another account may have claimed the address after validation.
            $email = $context->state->get('email');

            if (! is_string($email)) {
                throw $exception;
            }

            $user = $context->getSubject($this->model);
            $proposed = $user === null ? app($this->model) : clone $user;
            $proposed->setAttribute('email', $email);
            $storedEmail = $proposed->getAttributes()['email'] ?? null;
            // @phpstan-ignore filament.directQuery (The database email constraint covers every account, even those hidden by model scopes.)
            $query = $proposed->newQueryWithoutScopes();

            if ($user !== null) {
                $query->whereKeyNot($user->getKey());
            }

            if (is_string($storedEmail) && $query->where('email', $storedEmail)->sharedLock()->exists()) {
                throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => Localization::get('filament-panels::auth/validation.attributes.email')])]);
            }

            throw $exception;
        }
    }
}

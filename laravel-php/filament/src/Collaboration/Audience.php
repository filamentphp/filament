<?php

namespace Filament\Collaboration;

use Closure;
use Filament\Context;
use Filament\Localization;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use LogicException;

/** @internal */
class Audience
{
    public function __construct(
        public Context $context,
        protected Closure $authorizeUsing,
        public string $key,
        public string $page,
    ) {}

    public static function resolve(Context $context, bool $forRecord, ?Closure $authorizeUsing, ?string $name = null): ?self
    {
        if (! $forRecord && ! $authorizeUsing) {
            throw new LogicException('A page audience requires `authorizeUsing()`.');
        }

        $request = $context->request;
        $panel = Panel::fromRequest($request);
        $page = $request->route('filamentPage');
        $tenant = $context->getTenantIdentity();

        if (! is_string($page) || ($panel->hasTenancy() && ! $tenant)) {
            return null;
        }

        $target = ['page', $page];

        if ($forRecord) {
            $record = $context->getSubject();

            if (! $record instanceof Model || ($target = self::recordIdentity($record)) === null) {
                return null;
            }

            $shared = $panel->getParticipantAuthorizationCallback($record, $name);

            if ($shared && $authorizeUsing) {
                throw new LogicException('This record audience already has a participant check. Remove `authorizeUsing()` or use a separate `name()`.');
            }

            $authorizeUsing ??= $shared;
        }

        if (! $authorizeUsing) {
            return null;
        }

        $key = hash('sha256', json_encode([$panel->getId(), $tenant, $target, $name], JSON_THROW_ON_ERROR));

        return new self($context, $authorizeUsing, $key, $page);
    }

    /** @return list<string | null> | null */
    public static function recordIdentity(Model $record): ?array
    {
        $id = $record->getKey();

        if (! $record->exists || (! is_string($id) && ! is_int($id)) || $id === '') {
            return null;
        }

        return [...self::modelIdentity($record), (string) $id];
    }

    /** @return list<string | null> */
    public static function modelIdentity(Model $record): array
    {
        $connection = $record->getConnection();

        // The logical database survives moving servers, so hosts, ports and credentials stay out.
        $schema = $connection->getConfig('search_path');

        return ['model', $record->getMorphClass(), $connection->getName(), $connection->getDatabaseName(), is_string($schema) ? $schema : null, $connection->getTablePrefix(), $record->getTable()];
    }

    public static function identity(Authenticatable $participant): string
    {
        $id = $participant->getAuthIdentifier();

        if ((! is_string($id) && ! is_int($id)) || $id === '') {
            throw new LogicException('A participant needs a stable authentication identifier.');
        }

        return json_encode([Auth::getDefaultDriver(), $participant::class, (string) $id], JSON_THROW_ON_ERROR);
    }

    public static function displayName(Authenticatable $participant): string
    {
        $name = data_get($participant, 'name');

        return is_string($name) && filled($name) ? $name : Localization::get('filament-panels::collaboration.participant');
    }

    public function current(): ?Authenticatable
    {
        $user = $this->context->request->user();

        return $user instanceof Authenticatable ? $this->participant(self::identity($user)) : null;
    }

    public function participant(string $identity): ?Authenticatable
    {
        $parts = json_decode($identity, true);

        if (! is_array($parts) || ($parts[0] ?? null) !== Auth::getDefaultDriver() || ! is_string($parts[2] ?? null)) {
            return null;
        }

        $provider = config()->string('auth.guards.' . Auth::getDefaultDriver() . '.provider');
        $participant = Auth::createUserProvider($provider)?->retrieveById($parts[2]);

        if (! $participant || self::identity($participant) !== $identity) {
            return null;
        }

        $request = $this->context->request;
        $panel = Panel::fromRequest($request);
        $tenant = $request->attributes->get('filament.tenant');

        if (! $panel->allowsAccess($participant)) {
            return null;
        }

        if ($panel->hasEmailVerification() && (! $participant instanceof MustVerifyEmail || (! $participant->hasVerifiedEmail() && $panel->isEmailVerificationRequired($participant)))) {
            return null;
        }

        if ($tenant instanceof Model && (! $participant instanceof HasTenants || ! $participant->canAccessTenant($tenant))) {
            return null;
        }

        try {
            $decision = $this->context->evaluate($this->authorizeUsing, parameters: ['participant' => $participant]);
        } catch (AuthorizationException) {
            return null;
        }

        return ($decision === true || ($decision instanceof Response && $decision->allowed())) ? $participant : null;
    }
}

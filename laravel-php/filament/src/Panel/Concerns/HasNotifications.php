<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;
use Filament\Notifications\DatabaseNotifications;
use Filament\Notifications\FilamentBroadcastChannel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use JsonException;

trait HasNotifications
{
    protected bool | Closure $hasBroadcasting = true;

    protected bool | Closure $hasDatabaseNotifications = false;

    public function broadcasting(bool | Closure $condition = true): static
    {
        $this->hasBroadcasting = $condition;

        return $this;
    }

    public function hasBroadcasting(): bool
    {
        return (bool) app(Context::class)->evaluate($this->hasBroadcasting);
    }

    /**
     * @internal
     *
     * @return array{channel: string, scope: string} | null
     */
    public function getBroadcastNotifications(Context $context): ?array
    {
        $user = $context->request->user();

        if (! $context->request->route('filamentPage') || ! $user instanceof Model || ! $user instanceof Authenticatable) {
            return null;
        }

        $id = $user->getAuthIdentifier();

        if ((! is_int($id) && ! is_string($id)) || ! $this->hasBroadcasting()) {
            return null;
        }

        try {
            $scope = (new DatabaseNotifications($context, $user))->token();
        } catch (JsonException) {
            // Binary identifiers aren't safe to encode in a notification scope.
            return null;
        }

        return ['channel' => FilamentBroadcastChannel::channel($scope), 'scope' => $scope];
    }

    public function databaseNotifications(bool | Closure $condition = true): static
    {
        $this->hasDatabaseNotifications = $condition;

        return $this;
    }

    public function hasDatabaseNotifications(): bool
    {
        return (bool) app(Context::class)->evaluate($this->hasDatabaseNotifications);
    }

    /** @internal */
    public function canStoreDatabaseNotificationReferences(): bool
    {
        return $this->hasDatabaseNotifications !== false;
    }

    /** @internal */
    public function getDatabaseNotifications(Context $context): ?DatabaseNotifications
    {
        if (! $context->request->route('filamentPage') || ! $this->hasDatabaseNotifications()) {
            return null;
        }

        $user = $context->request->user();

        return $user instanceof Model && $user instanceof Authenticatable && $user->getAuthIdentifier() !== null
            ? new DatabaseNotifications($context, $user)
            : null;
    }
}

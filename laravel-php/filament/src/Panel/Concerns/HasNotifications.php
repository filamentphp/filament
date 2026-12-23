<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;
use Filament\Notifications\DatabaseNotifications;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

trait HasNotifications
{
    protected bool | Closure $hasDatabaseNotifications = false;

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

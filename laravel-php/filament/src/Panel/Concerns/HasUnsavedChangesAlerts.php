<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;

trait HasUnsavedChangesAlerts
{
    protected bool | Closure $hasUnsavedChangesAlerts = false;

    public function unsavedChangesAlerts(bool | Closure $condition = true): static
    {
        $this->hasUnsavedChangesAlerts = $condition;

        return $this;
    }

    public function hasUnsavedChangesAlerts(): bool
    {
        return app(Context::class)->evaluateBoolean($this->hasUnsavedChangesAlerts);
    }
}

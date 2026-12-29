<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;

trait HasTopNavigation
{
    protected bool | Closure $hasTopNavigation = false;

    public function topNavigation(bool | Closure $condition = true): static
    {
        $this->hasTopNavigation = $condition;

        return $this;
    }

    public function hasTopNavigation(): bool
    {
        return app(Context::class)->evaluateBoolean($this->hasTopNavigation);
    }
}

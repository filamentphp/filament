<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;

trait HasSidebar
{
    protected bool | Closure $isSidebarCollapsibleOnDesktop = false;

    protected bool | Closure $isSidebarFullyCollapsibleOnDesktop = false;

    protected bool | Closure $hasCollapsibleNavigationGroups = true;

    public function sidebarCollapsibleOnDesktop(bool | Closure $condition = true): static
    {
        $this->isSidebarCollapsibleOnDesktop = $condition;

        return $this;
    }

    public function sidebarFullyCollapsibleOnDesktop(bool | Closure $condition = true): static
    {
        $this->isSidebarFullyCollapsibleOnDesktop = $condition;

        return $this;
    }

    public function collapsibleNavigationGroups(bool | Closure $condition = true): static
    {
        $this->hasCollapsibleNavigationGroups = $condition;

        return $this;
    }

    public function isSidebarCollapsibleOnDesktop(): bool
    {
        return app(Context::class)->evaluateBoolean($this->isSidebarCollapsibleOnDesktop);
    }

    public function isSidebarFullyCollapsibleOnDesktop(): bool
    {
        return app(Context::class)->evaluateBoolean($this->isSidebarFullyCollapsibleOnDesktop);
    }

    public function hasCollapsibleNavigationGroups(): bool
    {
        return app(Context::class)->evaluateBoolean($this->hasCollapsibleNavigationGroups);
    }
}

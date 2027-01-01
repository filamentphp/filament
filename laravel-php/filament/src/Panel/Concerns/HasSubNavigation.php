<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;
use Filament\Pages\Enums\SubNavigationPosition;

trait HasSubNavigation
{
    protected SubNavigationPosition | Closure | null $subNavigationPosition = null;

    public function subNavigationPosition(SubNavigationPosition | Closure | null $position): static
    {
        $this->subNavigationPosition = $position;

        return $this;
    }

    public function getSubNavigationPosition(): SubNavigationPosition
    {
        $position = app(Context::class)->evaluate($this->subNavigationPosition);

        return $position instanceof SubNavigationPosition ? $position : SubNavigationPosition::Start;
    }
}

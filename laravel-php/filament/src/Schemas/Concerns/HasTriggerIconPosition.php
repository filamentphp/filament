<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Expression;
use Filament\IconPosition;

trait HasTriggerIconPosition
{
    /** @param IconPosition | string | Expression<IconPosition | string | null> | Closure | null $position */
    public function iconPosition(IconPosition | string | Expression | Closure | null $position): static
    {
        $this->iconPosition = $position;

        return $this;
    }
}

<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Expression;

trait CanHideTriggerLabel
{
    /**
     * Hides the visible label, which stays the accessible name.
     *
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function hiddenLabel(bool | Expression | Closure $condition = true): static
    {
        $this->isLabelHidden = $condition;

        return $this;
    }
}

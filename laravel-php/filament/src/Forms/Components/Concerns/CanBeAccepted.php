<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Expression;

trait CanBeAccepted
{
    /** @param bool | Expression<bool> | Closure $condition */
    public function accepted(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('accepted', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function declined(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('declined', $condition);
    }
}

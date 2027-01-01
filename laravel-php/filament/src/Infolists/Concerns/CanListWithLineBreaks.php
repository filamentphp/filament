<?php

namespace Filament\Infolists\Concerns;

use Closure;
use Filament\Expression;

trait CanListWithLineBreaks
{
    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isListWithLineBreaks = false;

    /** @param bool | Expression<bool> | Closure $condition */
    public function listWithLineBreaks(bool | Expression | Closure $condition = true): static
    {
        $this->isListWithLineBreaks = $condition;

        return $this;
    }
}

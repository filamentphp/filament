<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;

trait CanBeReadOnly
{
    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isReadOnly = false;

    /** @param bool | Expression<bool> | Closure $condition */
    public function readOnly(bool | Expression | Closure $condition = true): static
    {
        $this->isReadOnly = $condition;

        return $this;
    }

    public function isReadOnly(Context $context): bool
    {
        return $this->evaluateBoolean($this->isReadOnly, $context, 'readOnly');
    }
}

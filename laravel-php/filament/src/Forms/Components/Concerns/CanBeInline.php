<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;

trait CanBeInline
{
    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isInline = true;

    /**
     * Shows the label beside the control instead of above it. `inlineLabel()` takes precedence.
     *
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function inline(bool | Expression | Closure $condition = true): static
    {
        $this->isInline = $condition;

        return $this;
    }

    public function isInline(Context $context): bool
    {
        return $this->evaluateBoolean($this->isInline, $context, 'inline');
    }
}

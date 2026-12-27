<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;

trait CanBeInline
{
    /** @param bool | Expression<bool> | Closure $condition */
    public function inline(bool | Expression | Closure $condition = true): static
    {
        $this->isInline = $condition;

        return $this;
    }

    public function isInline(Context $context): bool
    {
        return $this->evaluateBoolean($this->isInline, $context, 'inline');
    }

    /**
     * A fixed inline label takes precedence over `inline()`.
     *
     * @param  array<string, mixed>  $props
     */
    protected function getInlineProp(array $props, Context $context): bool
    {
        if (($props['inlineLabel'] ?? false) && ! ($this->isLabelInline instanceof Expression)) {
            return false;
        }

        return $this->isInline($context);
    }
}

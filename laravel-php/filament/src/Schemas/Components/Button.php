<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Expression;
use Filament\Schemas\Concerns\CanHideTriggerLabel;
use Filament\Schemas\Concerns\HasTriggerBadge;
use Filament\Schemas\Concerns\HasTriggerIconPosition;
use Filament\Schemas\Concerns\HasTriggerSize;

/** A trigger drawn as a button, the default for an action. */
class Button extends Trigger
{
    use CanHideTriggerLabel;
    use HasTriggerBadge;
    use HasTriggerIconPosition;
    use HasTriggerSize;

    public function getKind(): string
    {
        return 'button';
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function outlined(bool | Expression | Closure $condition = true): static
    {
        $this->isOutlined = $condition;

        return $this;
    }

    /**
     * Shows the label from this breakpoint upwards, and only the icon below it.
     *
     * @param  'sm' | 'md' | 'lg' | 'xl' | '2xl' | Expression<string | null> | Closure | null  $breakpoint
     */
    public function labeledFrom(string | Expression | Closure | null $breakpoint): static
    {
        $this->labeledFrom = $breakpoint;

        return $this;
    }
}

<?php

namespace Filament\Schemas\Concerns;

use BackedEnum;
use Closure;
use Filament\Expression;

trait HasTriggerBadge
{
    /** @param string | int | float | Expression<string | int | float | null> | Closure | null $badge */
    public function badge(string | int | float | Expression | Closure | null $badge): static
    {
        $this->badge = $badge;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function badgeColor(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->badgeColor = $color;

        return $this;
    }
}

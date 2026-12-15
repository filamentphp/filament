<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Expression;
use Filament\Size;

trait HasTriggerSize
{
    /** @param Size | string | Expression<Size | string | null> | Closure | null $size */
    public function size(Size | string | Expression | Closure | null $size): static
    {
        $this->size = $size;

        return $this;
    }
}

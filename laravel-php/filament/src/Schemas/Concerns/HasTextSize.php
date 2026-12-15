<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\TextSize;

trait HasTextSize
{
    /** @var TextSize | string | Expression<TextSize | string | null> | Closure(mixed ...): (TextSize | string | null) | null */
    protected TextSize | string | Expression | Closure | null $size = null;

    /** @param TextSize | string | Expression<TextSize | string | null> | Closure | null $size */
    public function size(TextSize | string | Expression | Closure | null $size): static
    {
        $this->size = $size;

        return $this;
    }

    protected function getSize(Context $context): ?string
    {
        return TextSize::resolve($this->size, $context, 'size', $this);
    }
}

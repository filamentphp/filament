<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;
use LogicException;

trait HasTextSize
{
    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $size = null;

    /** @param string | Expression<string | null> | Closure | null $size */
    public function size(string | Expression | Closure | null $size): static
    {
        $this->size = $size;

        return $this;
    }

    protected function getSize(Context $context): ?string
    {
        $size = $context->prop('size', $this->size, $this);

        if (! in_array($size, [null, 'xs', 'sm', 'md', 'lg', 'xl'], true)) {
            throw new LogicException(sprintf('Unsupported text size [%s].', var_export($size, true)));
        }

        return $size;
    }
}

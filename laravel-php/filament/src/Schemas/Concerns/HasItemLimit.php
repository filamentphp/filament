<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Context;
use Filament\Forms\FormState;
use LogicException;

trait HasItemLimit
{
    /** @var int | Closure(mixed ...): int | null */
    protected int | Closure | null $itemLimit = null;

    public function itemLimit(int | Closure | null $limit): static
    {
        $this->itemLimit = $limit;

        return $this;
    }

    /** @internal */
    public function hasFixedItemLimit(): bool
    {
        return ! $this->itemLimit instanceof Closure;
    }

    public function getItemLimit(Context $context): int
    {
        $limit = $this->evaluate($this->itemLimit, $context->at(new FormState)->withExpressionValues(null)) ?? static::DEFAULT_ITEM_LIMIT;

        if (! is_int($limit) || $limit < 0) {
            throw new LogicException('The item limit must be a non-negative integer.');
        }

        return $limit;
    }
}

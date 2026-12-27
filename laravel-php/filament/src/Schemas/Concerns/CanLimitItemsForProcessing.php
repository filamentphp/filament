<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Context;
use Filament\Forms\FormState;
use LogicException;

trait CanLimitItemsForProcessing
{
    /** @var int | Closure(mixed ...): int | null */
    protected int | Closure | null $maxItemsForProcessing = null;

    public function maxItemsForProcessing(int | Closure | null $count): static
    {
        $this->maxItemsForProcessing = $count;

        return $this;
    }

    /** @internal */
    public function hasFixedMaxItemsForProcessing(): bool
    {
        return ! $this->maxItemsForProcessing instanceof Closure;
    }

    public function getMaxItemsForProcessing(Context $context): int
    {
        $limit = $this->evaluate($this->maxItemsForProcessing, $context->at(new FormState)->withExpressionValues(null)) ?? static::DEFAULT_MAX_ITEMS_FOR_PROCESSING;

        if (! is_int($limit) || $limit < 0) {
            throw new LogicException('The item limit must be a non-negative integer.');
        }

        return $limit;
    }
}

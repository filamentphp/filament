<?php

namespace Filament\Laravel\Forms\Concerns;

use Closure;
use Filament\Laravel\Context;
use Filament\Laravel\Forms\State;
use LogicException;

trait HasItemLimit
{
    /** @var int | Closure(mixed ...): int | null */
    protected int | Closure | null $maxItems = null;

    public function maxItems(int | Closure | null $limit): static
    {
        $this->maxItems = $limit;

        return $this;
    }

    public function getMaxItems(Context $context): int
    {
        $limit = $this->evaluate($this->maxItems, $context->at(new State)->withExpressionValues(null)) ?? static::DEFAULT_MAX_ITEMS;
        if (! is_int($limit) || $limit < 0) {
            throw new LogicException('The item limit must be a non-negative integer.');
        }

        return $limit;
    }
}

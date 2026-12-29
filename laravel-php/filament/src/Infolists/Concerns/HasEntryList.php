<?php

namespace Filament\Infolists\Concerns;

use Closure;
use Filament\Expression;
use Traversable;
use UnitEnum;

trait HasEntryList
{
    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $canWrap = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isListWithLineBreaks = false;

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && ($fromState || $this->hasState) && ! $this->hasLazyLoadedStateConfiguration() && $this->hasFixedItemSettings() && $this->canDisplayStateInBrowser()
            && ($this->attributeCase === null || ($this->hasState && ! $this->state instanceof Expression));
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function wrap(bool | Expression | Closure $condition = true): static
    {
        $this->canWrap = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function listWithLineBreaks(bool | Expression | Closure $condition = true): static
    {
        $this->isListWithLineBreaks = $condition;

        return $this;
    }

    protected function normalizeList(mixed $state): mixed
    {
        // A keyed array is usually a record, so only a list displays its items.
        if ((is_array($state) && array_is_list($state)) || ($state instanceof Traversable)) {
            $items = [];

            foreach ($state as $item) {
                $item = $this->normalizeItem($item);

                if ($item !== null) {
                    $items[] = $item;
                }
            }

            return $items === [] ? null : $items;
        }

        return $this->normalizeItem($state);
    }

    protected function normalizeItem(mixed $state): mixed
    {
        return $state instanceof UnitEnum ? $state : static::normalizeState($state);
    }
}

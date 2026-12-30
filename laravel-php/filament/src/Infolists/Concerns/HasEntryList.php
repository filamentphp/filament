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

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && ($fromState || $this->hasState) && ! $this->hasLazyLoadedStateConfiguration() && $this->hasFixedItemSettings() && $this->canDisplayStateInBrowser()
            && ($this->attributeCase === null || ($this->hasState && ! $this->state instanceof Expression));
    }

    /** @param bool | Expression<bool> | Closure | null $condition */
    public function wrap(bool | Expression | Closure | null $condition = true): static
    {
        $this->canWrap = $condition ?? true;

        return $this;
    }

    protected function normalizeList(mixed $state, bool $preserveBlankItems = false): mixed
    {
        // A keyed array is usually a record, so only a list displays its items.
        if ((is_array($state) && array_is_list($state)) || ($state instanceof Traversable)) {
            $items = [];

            foreach ($state as $item) {
                $value = $this->normalizeItem($item);

                if ($value !== null || $preserveBlankItems) {
                    $items[] = $value ?? $item;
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

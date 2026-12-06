<?php

namespace Filament\Schemas\Components\StateCasts;

use BackedEnum;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Illuminate\Support\Arr;
use Stringable;

class OptionsArrayStateCast implements StateCast
{
    public function __construct(
        protected bool $shouldCastToInteger = true,
    ) {}

    /**
     * @return array<string | int>
     */
    public function get(mixed $state): array
    {
        if (blank($state)) {
            return [];
        }

        if (! is_array($state)) {
            $state = json_decode($state, associative: true);
        }

        /** @var array<mixed> $state */
        $state = Arr::wrap($state);

        $items = [];

        foreach ($state as $stateItem) {
            if (blank($stateItem)) {
                continue;
            }

            // Each option must be a scalar or `BackedEnum`. Other values, such as nested
            // arrays, are skipped, as `strval()` below would throw a `TypeError`.
            if ((! is_scalar($stateItem)) && (! $stateItem instanceof BackedEnum) && (! $stateItem instanceof Stringable)) {
                continue;
            }

            if ($stateItem instanceof BackedEnum) {
                $stateItem = $stateItem->value;
            }

            if ($stateItem instanceof Stringable) {
                $stateItem = (string) $stateItem;
            }

            if (! $this->shouldCastToInteger) {
                $items[] = strval($stateItem);

                continue;
            }

            if (
                is_int($stateItem)
                || (
                    is_string($stateItem)
                    && ctype_digit($stateItem)
                    && (($stateItem === '0') || (! str($stateItem)->startsWith('0')))
                )
            ) {
                $max = (string) PHP_INT_MAX;

                if (
                    (strlen($stateItem) > strlen($max)) ||
                    ((strlen($stateItem) === strlen($max)) && (strcmp($stateItem, $max) > 0))
                ) {
                    $items[] = strval($stateItem);
                } else {
                    $items[] = intval($stateItem);
                }
            } else {
                $items[] = strval($stateItem);
            }
        }

        return $items;
    }

    /**
     * @return array<string>
     */
    public function set(mixed $state): array
    {
        if (blank($state)) {
            return [];
        }

        if (! is_array($state)) {
            $state = json_decode($state, associative: true);
        }

        /** @var array<mixed> $state */
        $state = Arr::wrap($state);

        $items = [];

        foreach ($state as $stateItem) {
            if (blank($stateItem)) {
                continue;
            }

            // Each option must be a scalar or `BackedEnum`. Other values, such as nested
            // arrays, are skipped, as `strval()` below would throw a `TypeError`.
            if ((! is_scalar($stateItem)) && (! $stateItem instanceof BackedEnum) && (! $stateItem instanceof Stringable)) {
                continue;
            }

            if ($stateItem instanceof BackedEnum) {
                $stateItem = $stateItem->value;
            }

            $items[] = strval($stateItem);
        }

        return $items;
    }
}

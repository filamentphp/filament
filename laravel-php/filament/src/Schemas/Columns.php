<?php

namespace Filament\Schemas;

use LogicException;

/** @internal */
class Columns
{
    /**
     * @template T of int | 'full'
     *
     * @param  array<string, T>  $previous
     * @param  array<string, T> | int  $columns
     * @return array<string, T | int>
     */
    public static function merge(array $previous, array | int $columns, bool $allowFull = false): array
    {
        if (is_int($columns)) {
            $columns = $allowFull ? ['default' => 1, 'lg' => $columns] : ['lg' => $columns];
        }

        return [...$previous, ...self::normalize($columns, $allowFull)];
    }

    /**
     * @template T of int | 'full'
     *
     * @param  array<string, T> | int  $columns
     * @return array<string, T | int>
     */
    public static function normalize(array | int $columns, bool $allowFull = false): array
    {
        if (is_int($columns)) {
            $columns = $columns === 1 ? [] : ['lg' => $columns];
        } elseif ($columns === []) {
            throw new LogicException('Specify at least one column breakpoint.');
        }

        foreach ($columns as $breakpoint => $count) {
            if (! in_array($breakpoint, ['default', 'sm', 'md', 'lg', 'xl', '2xl'], true)) {
                throw new LogicException("Unsupported column breakpoint [{$breakpoint}].");
            }

            if ($allowFull && $count === 'full') {
                continue;
            }

            if (! is_int($count) || $count < 1) {
                throw new LogicException($allowFull
                    ? "The column span at [{$breakpoint}] must be a positive integer or 'full'."
                    : "The column count at [{$breakpoint}] must be a positive integer.");
            }
        }

        return $columns;
    }
}

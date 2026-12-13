<?php

namespace Filament\Schemas\Components\StateCasts;

use Closure;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Illuminate\Support\Str;

class NumberStateCast implements StateCast
{
    /**
     * @param  array<string>  $stripCharacters
     */
    public function __construct(
        protected bool $isNullable = true,
        protected bool $isInteger = false,
        protected array $stripCharacters = [],
        protected bool | Closure $isTrimmed = false,
    ) {}

    public function get(mixed $state): int | float | null
    {
        if (is_string($state)) {
            $state = str_replace($this->stripCharacters, '', $state);

            if (value($this->isTrimmed)) {
                $state = Str::trim($state);
            }
        }

        if ($this->isNullable && blank($state)) {
            return null;
        }

        return $this->isInteger ? $this->castToInteger($state) : $this->castToFloat($state);
    }

    public function set(mixed $state): int | float | string | null
    {
        if (is_string($state)) {
            $state = str_replace($this->stripCharacters, '', $state);
        }

        if ($this->isNullable && blank($state)) {
            return null;
        }

        if (! $this->isInteger) {
            return $this->castToFloat($state);
        }

        // Leave invalid numbers for the `integer` rule instead of truncating them during hydration.
        $integer = $this->castToInteger($state);

        if ($integer === null) {
            return $state;
        }

        // Livewire sends raw state through JavaScript, which cannot represent every PHP integer.
        return abs($integer) > 9_007_199_254_740_991 ? (string) $integer : $integer;
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function castToInteger(mixed $state): ?int
    {
        if (is_float($state)) {
            return (($state >= PHP_INT_MIN) && ($state < (PHP_INT_MAX + 1)) && (floor($state) === $state)) ? (int) $state : null;
        }

        if (! is_string($state) || ! is_numeric($state)) {
            return intval($state);
        }

        // A database decimal such as `123.00` can be converted without passing through a float.
        $integer = preg_replace('/(?<=[0-9])\.0*\s*$/', '', $state) + 0;

        return is_int($integer) ? $integer : null;
    }

    protected function castToFloat(mixed $state): float
    {
        // Negative zero is saved as `0`, as it is not preserved when the state is encoded as JSON.
        return floatval($state) + 0.0;
    }
}

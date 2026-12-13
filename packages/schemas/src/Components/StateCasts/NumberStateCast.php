<?php

namespace Filament\Schemas\Components\StateCasts;

use Closure;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Illuminate\Support\Str;

use function Filament\Support\parse_integer;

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

        if (! $this->isInteger) {
            return $this->castToFloat($state);
        }

        return is_numeric($state) ? parse_integer($state) : intval($state);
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

        if (! is_numeric($state)) {
            return intval($state);
        }

        // Leave invalid numbers for the `integer` rule instead of truncating them during hydration.
        $integer = parse_integer($state);

        if ($integer === null) {
            return $state;
        }

        // Livewire sends raw state through JavaScript, which cannot represent every PHP integer.
        return abs($integer) > 9_007_199_254_740_991 ? (string) $integer : $integer;
    }

    protected function castToFloat(mixed $state): float
    {
        // Negative zero is saved as `0`, as it is not preserved when the state is encoded as JSON.
        return floatval($state) + 0.0;
    }
}

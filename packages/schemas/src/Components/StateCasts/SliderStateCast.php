<?php

namespace Filament\Schemas\Components\StateCasts;

use Filament\Schemas\Components\StateCasts\Contracts\StateCast;

class SliderStateCast implements StateCast
{
    public function __construct(
        protected ?int $decimalPlaces = null,
    ) {}

    /**
     * @return float | array<float>
     */
    public function get(mixed $state): float | array
    {
        if (is_array($state)) {
            return array_map($this->castToFloat(...), $state);
        }

        return $this->castToFloat($state);
    }

    /**
     * @return float | array<float>
     */
    public function set(mixed $state): float | array
    {
        return $this->get($state);
    }

    protected function castToFloat(mixed $state): float
    {
        $state = floatval($state);

        if (filled($this->decimalPlaces)) {
            $state = round($state, $this->decimalPlaces);
        }

        // Negative zero is saved as `0`, as it is not preserved when the state is encoded as JSON.
        return $state + 0.0;
    }
}

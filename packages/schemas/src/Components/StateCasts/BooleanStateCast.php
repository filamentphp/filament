<?php

namespace Filament\Schemas\Components\StateCasts;

use Filament\Schemas\Components\StateCasts\Contracts\StateCast;

class BooleanStateCast implements StateCast
{
    public function __construct(
        protected bool $isNullable = true,
        protected bool $isStoredAsInteger = false,
    ) {}

    public function get(mixed $state): ?bool
    {
        if (blank($state)) {
            return $this->isNullable ? null : false;
        }

        return boolval($state);
    }

    public function set(mixed $state): bool | int | null
    {
        if (blank($state)) {
            return $this->isNullable ? null : ($this->isStoredAsInteger ? 0 : false);
        }

        if ($this->isStoredAsInteger) {
            return $state ? 1 : 0;
        }

        return boolval($state);
    }
}

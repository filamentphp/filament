<?php

declare(strict_types=1);

namespace Filament\Schemas\Components\StateCasts;

use Filament\Schemas\Components\StateCasts\Contracts\StateCast;

class BooleanStateCast implements StateCast
{
    public function __construct(
        protected bool $isNullable = true,
        protected bool $isStoredAsInt = false,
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
            return $this->isNullable ? null : ($this->isStoredAsInt ? 0 : false);
        }

        if ($this->isStoredAsInt) {
            return $state ? 1 : 0;
        }

        return boolval($state);
    }
}

<?php

declare(strict_types=1);

namespace Filament\Contracts;

use BackedEnum;

interface HasColor
{
    public function getColor(): string | BackedEnum | null;
}

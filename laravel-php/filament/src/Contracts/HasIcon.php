<?php

declare(strict_types=1);

namespace Filament\Contracts;

use BackedEnum;

interface HasIcon
{
    public function getIcon(): string | BackedEnum | null;
}

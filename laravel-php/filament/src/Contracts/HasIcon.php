<?php

namespace Filament\Contracts;

use BackedEnum;

interface HasIcon
{
    public function getIcon(): string | BackedEnum | null;
}

<?php

declare(strict_types=1);

namespace Filament\Contracts;

use BackedEnum;
use Filament\Attribute;

interface HasAttribute extends BackedEnum
{
    public function getAttribute(): Attribute;
}

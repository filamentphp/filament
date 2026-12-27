<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Enums;

enum IntegerBackedEnum: int
{
    case Zero = 0;
    case One = 1;
    case Two = 2;
    case Three = 3;
}

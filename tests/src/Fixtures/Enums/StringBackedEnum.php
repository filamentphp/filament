<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Enums;

enum StringBackedEnum: string
{
    case One = 'one';
    case Two = 'two';
    case Three = 'three';
}

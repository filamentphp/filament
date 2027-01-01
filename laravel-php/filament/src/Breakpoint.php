<?php

declare(strict_types=1);

namespace Filament;

enum Breakpoint: string
{
    case Default = 'default';
    case Sm = 'sm';
    case Md = 'md';
    case Lg = 'lg';
    case Xl = 'xl';
    case TwoXl = '2xl';
}

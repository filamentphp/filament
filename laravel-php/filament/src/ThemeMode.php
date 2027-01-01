<?php

declare(strict_types=1);

namespace Filament;

/** Whether a panel appears light, dark or follows the operating system. */
enum ThemeMode: string
{
    case System = 'system';
    case Light = 'light';
    case Dark = 'dark';
}

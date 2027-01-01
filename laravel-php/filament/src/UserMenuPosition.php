<?php

declare(strict_types=1);

namespace Filament;

/** Where a panel shows its user menu. */
enum UserMenuPosition: string
{
    case Topbar = 'topbar';
    case Sidebar = 'sidebar';
}

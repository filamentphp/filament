<?php

declare(strict_types=1);

namespace Filament;

use Closure;

class SimplePage extends Page
{
    /** @var bool | (Closure(mixed ...): bool) */
    protected bool | Closure $shouldRegisterNavigation = false;
}

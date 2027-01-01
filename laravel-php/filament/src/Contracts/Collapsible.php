<?php

declare(strict_types=1);

namespace Filament\Contracts;

interface Collapsible
{
    public function isCollapsible(): bool;

    public function isCollapsed(): bool;
}

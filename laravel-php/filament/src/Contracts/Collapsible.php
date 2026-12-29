<?php

namespace Filament\Contracts;

interface Collapsible
{
    public function isCollapsible(): bool;

    public function isCollapsed(): bool;
}

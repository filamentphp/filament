<?php

namespace Filament\Schemas\Components;

use Filament\Schemas\Concerns\HasTriggerBadge;

/** A trigger drawn as an item in a dropdown menu. An action group draws each of its actions with one. */
class DropdownItem extends Trigger
{
    use HasTriggerBadge;

    public function getKind(): string
    {
        return 'dropdownItem';
    }
}

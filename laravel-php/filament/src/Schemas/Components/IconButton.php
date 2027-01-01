<?php

declare(strict_types=1);

namespace Filament\Schemas\Components;

use Filament\Schemas\Concerns\HasTriggerBadge;
use Filament\Schemas\Concerns\HasTriggerSize;

/** A trigger that shows only its icon, with the label as its accessible name. The default for an action group. */
class IconButton extends Trigger
{
    use HasTriggerBadge;
    use HasTriggerSize;

    public function getKind(): string
    {
        return 'iconButton';
    }
}

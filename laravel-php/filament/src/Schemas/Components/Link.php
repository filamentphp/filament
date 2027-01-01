<?php

declare(strict_types=1);

namespace Filament\Schemas\Components;

use Filament\Schemas\Concerns\CanHideTriggerLabel;
use Filament\Schemas\Concerns\HasTriggerBadge;
use Filament\Schemas\Concerns\HasTriggerIconPosition;
use Filament\Schemas\Concerns\HasTriggerSize;

/** A trigger drawn as a text link, even when it runs a server action. */
class Link extends Trigger
{
    use CanHideTriggerLabel;
    use HasTriggerBadge;
    use HasTriggerIconPosition;
    use HasTriggerSize;

    public function getKind(): string
    {
        return 'link';
    }
}

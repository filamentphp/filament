<?php

declare(strict_types=1);

namespace Filament\Schemas\Components;

use Filament\Schemas\Concerns\HasTriggerIconPosition;
use Filament\Schemas\Concerns\HasTriggerSize;

/** A trigger drawn as a badge. */
class Badge extends Trigger
{
    use HasTriggerIconPosition;
    use HasTriggerSize;

    public function getKind(): string
    {
        return 'badge';
    }
}

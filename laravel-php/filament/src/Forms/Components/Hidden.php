<?php

declare(strict_types=1);

namespace Filament\Forms\Components;

use Filament\Context;

class Hidden extends Field
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    public function getType(): string
    {
        return 'hidden';
    }

    public function canPreserveValue(Context $context): bool
    {
        return false;
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }
}

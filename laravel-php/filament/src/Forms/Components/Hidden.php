<?php

namespace Filament\Forms\Components;

class Hidden extends Field
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    public function getType(): string
    {
        return 'hidden';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }
}

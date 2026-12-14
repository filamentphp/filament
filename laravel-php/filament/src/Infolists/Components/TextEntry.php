<?php

namespace Filament\Infolists\Components;

class TextEntry extends Entry
{
    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && ($fromState || $this->hasState) && $this->hasFixedItemSettings();
    }

    public function getType(): string
    {
        return 'text-entry';
    }
}

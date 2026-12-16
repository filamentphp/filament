<?php

namespace Filament\Forms\Components;

use Filament\Context;

class Checkbox extends Field
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected mixed $default = false;

    public function getType(): string
    {
        return 'checkbox';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return match ($value) {
            1, '1' => true,
            0, '0' => false,
            default => $value,
        };
    }

    protected function getTypeRules(Context $context): array
    {
        return ['boolean'];
    }
}

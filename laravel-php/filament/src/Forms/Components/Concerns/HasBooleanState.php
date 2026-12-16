<?php

namespace Filament\Forms\Components\Concerns;

use Filament\Context;

/**
 * Holds `true` or `false`. Loaded values become booleans as Classic's boolean state cast makes them; submitted values
 * that Laravel's `boolean` rule accepts, and blank ones, become booleans, and any other value fails validation.
 */
trait HasBooleanState
{
    public function toBrowser(Context $context, mixed $value): mixed
    {
        return blank($value) ? false : boolval($value);
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return match ($value) {
            true, 1, '1' => true,
            false, 0, '0', '', null => false,
            default => $value,
        };
    }

    protected function getTypeRules(Context $context): array
    {
        return ['boolean'];
    }
}

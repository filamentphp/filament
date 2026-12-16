<?php

namespace Filament\Forms\Components\Concerns;

use Filament\Context;

/**
 * Holds `true` or `false`. Loaded values that Laravel's `boolean` rule accepts, and blank ones, become booleans;
 * any other value stays as it is, so it fails validation.
 */
trait HasBooleanState
{
    public function toBrowser(Context $context, mixed $value): mixed
    {
        return static::toBoolean($value);
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return static::toBoolean($value);
    }

    protected function getTypeRules(Context $context): array
    {
        return ['boolean'];
    }

    protected static function toBoolean(mixed $value): mixed
    {
        return match ($value) {
            true, 1, '1' => true,
            false, 0, '0', '', null => false,
            default => $value,
        };
    }
}

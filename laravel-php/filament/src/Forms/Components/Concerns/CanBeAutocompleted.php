<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;

trait CanBeAutocompleted
{
    /** @var bool | string | Expression<string> | Closure(mixed ...): (bool | string | null) | null */
    protected bool | string | Expression | Closure | null $autocomplete = null;

    /** @param bool | string | Expression<string> | Closure | null $autocomplete */
    public function autocomplete(bool | string | Expression | Closure | null $autocomplete = true): static
    {
        $this->autocomplete = $autocomplete;

        return $this;
    }

    public function getAutocomplete(Context $context): ?string
    {
        return static::onOff($context->prop('autocomplete', $this->autocomplete, $this));
    }

    /** `true` and `false` become `on` and `off`, as in the HTML attribute. */
    protected static function onOff(mixed $value): ?string
    {
        return match ($value) {
            true => 'on',
            false => 'off',
            default => is_string($value) && $value !== '' ? $value : null,
        };
    }
}

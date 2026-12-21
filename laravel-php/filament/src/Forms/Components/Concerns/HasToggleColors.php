<?php

namespace Filament\Forms\Components\Concerns;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;

trait HasToggleColors
{
    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $offColor = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $onColor = null;

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function offColor(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->offColor = $color;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function onColor(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->onColor = $color;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    private function evaluateToggleColor(string | BackedEnum | Expression | Closure | null $color, ?string $default, Context $context, string $name): ?string
    {
        $color = $context->prop($name, (($default !== null) && ($color instanceof Expression)) ? $color->orIfNull($default) : $color, $this) ?? $default;

        return $color === null ? null : Color::resolveName($color, 'toggle');
    }
}

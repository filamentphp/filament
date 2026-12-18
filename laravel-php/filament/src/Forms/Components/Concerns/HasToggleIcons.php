<?php

namespace Filament\Forms\Components\Concerns;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Expression;
use LogicException;

trait HasToggleIcons
{
    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $offIcon = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $onIcon = null;

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $icon */
    public function offIcon(string | BackedEnum | Expression | Closure | null $icon): static
    {
        $this->offIcon = $icon;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $icon */
    public function onIcon(string | BackedEnum | Expression | Closure | null $icon): static
    {
        $this->onIcon = $icon;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $icon */
    private function evaluateToggleIcon(string | BackedEnum | Expression | Closure | null $icon, Context $context, string $name): ?string
    {
        $result = $context->prop($name, $icon, $this);

        if ($result instanceof BackedEnum) {
            $result = $result->value;
        }

        if ($result !== null && ! is_string($result)) {
            throw new LogicException('A toggle icon must be a string or a string-backed enum.');
        }

        return $result === '' ? null : $result;
    }
}

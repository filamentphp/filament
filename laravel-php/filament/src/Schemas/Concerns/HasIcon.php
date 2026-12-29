<?php

namespace Filament\Schemas\Concerns;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Schemas\Components\Component;
use LogicException;

trait HasIcon
{
    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $icon = null;

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $icon */
    public function icon(string | BackedEnum | Expression | Closure | null $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{icon?: string | null}
     */
    protected function getIconProps(Context $context, ?Component $component = null, array $parameters = []): array
    {
        // A blank icon is no icon, as Classic renders nothing for it.
        if (($this->icon === null) || ($this->icon === '')) {
            return [];
        }

        return ['icon' => $this->normalizeIcon($context->prop('icon', $this->icon, $component, $parameters))];
    }

    protected function normalizeIcon(mixed $icon): ?string
    {
        if ($icon instanceof BackedEnum) {
            $icon = $icon->value;
        }

        if ($icon !== null && ! is_string($icon)) {
            throw new LogicException('An icon must be a string or a string-backed enum.');
        }

        return ($icon === '') ? null : $icon;
    }
}

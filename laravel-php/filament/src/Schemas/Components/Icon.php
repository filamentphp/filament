<?php

namespace Filament\Schemas\Components;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Schemas\Concerns\HasIcon;
use Filament\Schemas\Concerns\HasIconSize;

class Icon extends Component
{
    use HasIcon;
    use HasIconSize;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $color = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $tooltip = null;

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure $icon */
    public function __construct(string | BackedEnum | Expression | Closure $icon)
    {
        $this->icon($icon);
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure $icon */
    public static function make(string | BackedEnum | Expression | Closure $icon): static
    {
        return app(static::class, ['icon' => $icon]);
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function color(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->color = $color instanceof Expression ? $color->orIfNull('primary') : $color;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $tooltip */
    public function tooltip(string | Expression | Closure | null $tooltip): static
    {
        $this->tooltip = $tooltip;

        return $this;
    }

    public function getType(): string
    {
        return 'icon';
    }

    public function getProps(Context $context): array
    {
        $props = [
            ...$this->getIconProps($context, $this),
            'color' => Color::resolveName($context->prop('color', $this->color, $this) ?? 'primary', 'icon'),
        ];

        if ($this->size !== null) {
            $props['size'] = $this->getSize($context);
        }

        if ($this->tooltip !== null) {
            $props['tooltip'] = $context->prop('tooltip', $this->tooltip, $this);
        }

        return $props;
    }
}

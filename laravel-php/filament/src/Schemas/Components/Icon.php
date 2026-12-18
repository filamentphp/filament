<?php

namespace Filament\Schemas\Components;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\IconSize;
use Filament\Schemas\Concerns\HasIcon;
use LogicException;

class Icon extends Component
{
    use HasIcon;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $color = null;

    /** @var IconSize | string | Expression<IconSize | string | null> | Closure(mixed ...): (IconSize | string | null) | null */
    protected IconSize | string | Expression | Closure | null $size = null;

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

    /** @param IconSize | string | Expression<IconSize | string | null> | Closure | null $size */
    public function size(IconSize | string | Expression | Closure | null $size): static
    {
        $this->size = $size;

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
            $normalize = static function (mixed $size): ?string {
                if (blank($size) || ($size === 'base')) {
                    return null;
                }

                $size = $size instanceof IconSize ? $size->value : $size;

                if (! is_string($size) || IconSize::tryFrom($size) === null) {
                    throw new LogicException(sprintf('Unsupported icon size [%s].', var_export($size, true)));
                }

                return $size;
            };
            $size = $this->size instanceof Expression ? $this->size->mapResults($normalize) : $this->size;
            $props['size'] = $normalize($context->prop('size', $size, $this));
        }

        if ($this->tooltip !== null) {
            $props['tooltip'] = $context->prop('tooltip', $this->tooltip, $this);
        }

        return $props;
    }
}

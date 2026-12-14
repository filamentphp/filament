<?php

namespace Filament\Schema\Components;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Illuminate\Support\Str;
use LogicException;

abstract class ActionTrigger extends Component
{
    protected string | Expression | Closure $label;

    protected string | Expression | Closure | null $icon = null;

    protected string | BackedEnum | Expression | Closure | null $color = null;

    public function __construct(string $key)
    {
        $this->key = $key;
        $this->label = Str::ucfirst(str_replace(['-', '_'], ' ', Str::kebab(Str::afterLast($key, '.'))));
    }

    public static function make(string $key): static
    {
        return app(static::class, ['key' => $key]);
    }

    /** @param string | Expression<string> | Closure $label */
    public function label(string | Expression | Closure $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $icon */
    public function icon(string | Expression | Closure | null $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function color(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->color = $color;

        return $this;
    }

    public function validate(): void
    {
        if ($this->key === null || $this->key === '') {
            throw new LogicException('An action needs a key.');
        }
    }

    public function getProps(Context $context): array
    {
        $color = $context->prop('color', $this->color, $this);

        return [
            'label' => $context->prop('label', $this->label, $this),
            ...($this->icon === null ? [] : ['icon' => $context->prop('icon', $this->icon, $this)]),
            ...($this->color !== null ? ['color' => $color === null ? null : Color::resolveName($color, 'action')] : []),
            'disabled' => $this->isDisabled($context),
        ];
    }
}

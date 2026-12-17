<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Context;
use Filament\Expression;

class Fieldset extends Component
{
    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isContained = true;

    /** @param string | Expression<string | null> | Closure(mixed ...): (string | null) | null $label */
    public function __construct(protected string | Expression | Closure | null $label = null)
    {
        $this->columns(2);
    }

    /** @param string | Expression<string | null> | Closure | null $label */
    public static function make(string | Expression | Closure | null $label = null): static
    {
        return app(static::class, ['label' => $label]);
    }

    /** @param string | Expression<string | null> | Closure | null $label */
    public function label(string | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function contained(bool | Expression | Closure $condition = true): static
    {
        $this->isContained = $condition;

        return $this;
    }

    public function getType(): string
    {
        return 'fieldset';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    public function getProps(Context $context): array
    {
        $label = $context->prop('label', $this->label, $this);

        return [
            'label' => $label === '' ? null : $label,
            ...($this->isContained === true ? [] : ['contained' => $this->evaluateBoolean($this->isContained, $context, 'contained')]),
        ];
    }
}

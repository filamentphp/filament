<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Html;
use Filament\Schemas\Concerns\EntanglesStateWithSingularRelationship;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;

class Fieldset extends Component
{
    use EntanglesStateWithSingularRelationship;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isContained = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isLabelHidden = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $isMarkedAsRequired = null;

    /** @param string | Htmlable | Expression<string | null> | Closure(mixed ...): (string | Htmlable | null) | null $label */
    public function __construct(
        protected string | Htmlable | Expression | Closure | null $label = null,
    ) {
        $this->columns(2);
    }

    /** @param string | Htmlable | Expression<string | null> | Closure | null $label */
    public static function make(string | Htmlable | Expression | Closure | null $label = null): static
    {
        return app(static::class, ['label' => $label]);
    }

    /** @param string | Htmlable | Expression<string | null> | Closure | null $label */
    public function label(string | Htmlable | Expression | Closure | null $label): static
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

    /** @param bool | Expression<bool> | Closure $condition */
    public function hiddenLabel(bool | Expression | Closure $condition = true): static
    {
        $this->isLabelHidden = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure | null $condition */
    public function markAsRequired(bool | Expression | Closure | null $condition = true): static
    {
        $this->isMarkedAsRequired = $condition;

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
        $label = $this->label;

        if ($label instanceof Expression) {
            $label = $label->mapResults(static fn (mixed $value): ?string => is_string($value) || $value === null
                ? $value
                : throw new LogicException('Fieldset label expressions must return strings or null.'));
        }

        $label = $context->prop('label', $label, $this);

        if ($label !== null && ! is_string($label) && ! ($label instanceof Htmlable)) {
            throw new LogicException('Fieldset labels must be a string, an Htmlable or null.');
        }

        return [
            'label' => ($label === null || $label === '') ? null : Html::content($label),
            ...($this->isContained === true ? [] : ['contained' => $this->evaluateBoolean($this->isContained, $context, 'contained')]),
            ...($this->isLabelHidden === false ? [] : ['hiddenLabel' => $this->evaluateBoolean($this->isLabelHidden, $context, 'hiddenLabel')]),
            ...(($this->isMarkedAsRequired === null || $this->isMarkedAsRequired === false) ? [] : ['markedAsRequired' => $this->evaluateBoolean($this->isMarkedAsRequired, $context, 'markedAsRequired')]),
        ];
    }
}

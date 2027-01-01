<?php

namespace Filament\Resources\Filters;

use BackedEnum;
use Closure;
use Filament\Concerns\HasAttributeCase;
use Filament\Contracts\HasAttribute;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Filament\Tables\Table;

class TextFilter extends BaseFilter
{
    use EvaluatesResourceCallbacks;
    use HasAttributeCase;

    protected ?string $attribute = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $label = null;

    /** @var string | int | BackedEnum | Closure(mixed ...): (string | int | BackedEnum | null) | null */
    protected string | int | BackedEnum | Closure | null $defaultState = null;

    public static function fromAttribute(HasAttribute $case): static
    {
        $attribute = $case->getAttribute();
        $filter = static::make($attribute->getName());
        $filter->attributeCase = $case;

        // A label callback or expression takes form context, which filtering a list doesn't have.
        if (is_string($label = $attribute->getLabel())) {
            $filter->label($label);
        }

        return $filter;
    }

    public function label(string | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(): ?string
    {
        return $this->label instanceof Closure ? $this->evaluate($this->label, ['filter' => $this]) : $this->label;
    }

    public function attribute(?string $name): static
    {
        $this->attribute = $name;

        return $this;
    }

    public function getAttribute(): string
    {
        return $this->attribute ?? $this->getName();
    }

    public function default(string | int | BackedEnum | Closure | null $state): static
    {
        $this->defaultState = $state;

        return $this;
    }

    public function getDefaultState(?Table $table = null): ?string
    {
        $state = $this->defaultState instanceof Closure ? $this->evaluate($this->defaultState, ['filter' => $this, 'table' => $table]) : $this->defaultState;

        return blank($state) ? null : (string) ($state instanceof BackedEnum ? $state->value : $state);
    }

    /** @return scalar | list<string> | null */
    public function resolveValue(mixed $value): array | bool | float | int | string | null
    {
        return is_scalar($value) ? $value : null;
    }
}

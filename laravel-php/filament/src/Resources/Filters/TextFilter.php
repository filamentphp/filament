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

    /** @var string | int | BackedEnum | Closure(mixed ...): (string | int | BackedEnum | null) | null */
    protected string | int | BackedEnum | Closure | null $defaultState = null;

    public static function fromAttribute(HasAttribute $case): static
    {
        $filter = static::make($case->getAttribute()->getName());
        $filter->attributeCase = $case;

        return $filter;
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

<?php

namespace Filament\Resources\Filters;

use Filament\Concerns\HasAttributeCase;
use Filament\Contracts\HasAttribute;

class TextFilter extends BaseFilter
{
    use HasAttributeCase;

    protected ?string $attribute = null;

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

    public function resolveValue(mixed $value): bool | float | int | string | null
    {
        return is_scalar($value) ? $value : null;
    }
}

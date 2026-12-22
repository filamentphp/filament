<?php

namespace Filament\Resources\Filters;

class TextFilter extends BaseFilter
{
    protected ?string $attribute = null;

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

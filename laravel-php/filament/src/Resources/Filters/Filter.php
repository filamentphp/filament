<?php

namespace Filament\Resources\Filters;

class Filter
{
    protected ?string $attribute = null;

    public function __construct(
        protected string $name,
    ) {}

    public static function make(string $name): static
    {
        return app(static::class, ['name' => $name]);
    }

    public function getName(): string
    {
        return $this->name;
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

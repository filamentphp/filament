<?php

namespace Filament\Resources\Filters;

abstract class BaseFilter
{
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

    public function getAttribute(): string
    {
        return $this->getName();
    }

    /** @return scalar | array<array-key, mixed> | null */
    abstract public function resolveValue(mixed $value): array | bool | float | int | string | null;
}

<?php

namespace Filament\Laravel\Schema;

use Closure;
use Filament\Laravel\Context;

abstract class Component
{
    protected ?string $key = null;

    /** @var bool | Closure(Context): bool */
    protected bool | Closure $isHidden = false;

    /** @var list<Component> | Closure(Context): list<Component> */
    protected array | Closure $schema = [];

    public function key(?string $key): static
    {
        $this->key = $key;

        return $this;
    }

    public function getKey(): ?string
    {
        return $this->key;
    }

    /** @param bool | Closure(Context): bool $condition */
    public function hidden(bool | Closure $condition): static
    {
        $this->isHidden = $condition;

        return $this;
    }

    /** @param bool | Closure(Context): bool $condition */
    public function visible(bool | Closure $condition): static
    {
        return $this->hidden($condition instanceof Closure
            ? static fn (Context $context): bool => ! $condition($context)
            : ! $condition);
    }

    public function isHidden(Context $context): bool
    {
        return $this->isHidden instanceof Closure ? ($this->isHidden)($context) : $this->isHidden;
    }

    /** @param list<Component> | Closure(Context): list<Component> $components */
    public function schema(array | Closure $components): static
    {
        $this->schema = $components;

        return $this;
    }

    /** @return list<Component> */
    public function getSchema(?Context $context = null): array
    {
        if ($this->schema instanceof Closure) {
            return $context === null ? [] : ($this->schema)($context);
        }

        return $this->schema;
    }

    abstract public function getType(): string;

    /** @return array<string, mixed> */
    public function getProps(Context $context): array
    {
        return [];
    }
}

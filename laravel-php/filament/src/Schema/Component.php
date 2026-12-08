<?php

namespace Filament\Laravel\Schema;

use Closure;
use Filament\Laravel\Context;
use Filament\Laravel\Method;

abstract class Component
{
    protected ?string $key = null;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isHidden = false;

    /** @var list<Component> | Closure(mixed ...): list<Component> */
    protected array | Closure $schema = [];

    protected string $statePath = '';

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isDisabled = false;

    /** @var Closure(mixed ...): void | null */
    protected ?Closure $afterStateUpdated = null;

    /** @var array<string, Method> */
    protected array $methods = [];

    public function statePath(string $path): static
    {
        $this->statePath = $path;

        return $this;
    }

    public function getStatePath(): string
    {
        return $this->statePath;
    }

    public function disabled(bool | Closure $condition = true): static
    {
        $this->isDisabled = $condition;

        return $this;
    }

    public function isDisabled(Context $context): bool
    {
        return $this->evaluate($this->isDisabled, $context);
    }

    public function afterStateUpdated(Closure $callback): static
    {
        $this->afterStateUpdated = $callback;

        return $this;
    }

    /** @return Closure(mixed ...): void | null */
    public function getAfterStateUpdated(): ?Closure
    {
        return $this->afterStateUpdated;
    }

    /** @param array<string, Method> $methods */
    public function methods(array $methods): static
    {
        $this->methods = $methods;

        return $this;
    }

    /** @return array<string, Method> */
    public function getMethods(): array
    {
        return $this->methods;
    }

    public function key(?string $key): static
    {
        $this->key = $key;

        return $this;
    }

    public function getKey(): ?string
    {
        return $this->key;
    }

    public function hidden(bool | Closure $condition = true): static
    {
        $this->isHidden = $condition;

        return $this;
    }

    public function visible(bool | Closure $condition = true): static
    {
        return $this->hidden($condition instanceof Closure
            ? fn (Context $context): bool => ! $this->evaluate($condition, $context)
            : ! $condition);
    }

    public function isHidden(Context $context): bool
    {
        return $this->evaluate($this->isHidden, $context);
    }

    /** @param list<Component> | Closure $components */
    public function schema(array | Closure $components): static
    {
        $this->schema = $components;

        return $this;
    }

    /** @return list<Component> */
    public function getSchema(?Context $context = null): array
    {
        if ($this->schema instanceof Closure) {
            return $context === null ? [] : $this->evaluate($this->schema, $context);
        }

        return $this->schema;
    }

    /**
     * @template TValue
     * @template TResult = mixed
     *
     * @param  TValue | Closure(mixed ...): TResult  $value
     * @param  array<string, mixed>  $parameters
     * @return ($value is Closure ? TResult : TValue)
     */
    public function evaluate(mixed $value, Context $context, array $parameters = []): mixed
    {
        return $context->evaluate($value, $this, $parameters);
    }

    abstract public function getType(): string;

    /** @return array<string, mixed> */
    public function getProps(Context $context): array
    {
        return [];
    }
}

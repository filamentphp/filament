<?php

namespace Filament\Laravel\Schema;

use Closure;
use Filament\Laravel\Context;
use Filament\Laravel\Expression;
use Filament\Laravel\Method;
use LogicException;

abstract class Component
{
    protected ?string $key = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isHidden = false;

    /** @var list<Component> | Closure(mixed ...): list<Component> */
    protected array | Closure $schema = [];

    protected string $statePath = '';

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isDisabled = false;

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

    /** @param bool | Expression<bool> | Closure $condition */
    public function disabled(bool | Expression | Closure $condition = true): static
    {
        $this->isDisabled = $condition;

        return $this;
    }

    public function isDisabled(Context $context): bool
    {
        return $this->evaluateBoolean($this->isDisabled, $context);
    }

    /** @return Expression<bool> | null */
    public function getDisabledExpression(): ?Expression
    {
        return $this->isDisabled instanceof Expression ? $this->isDisabled : null;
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

    /** @param bool | Expression<bool> | Closure $condition */
    public function hidden(bool | Expression | Closure $condition = true): static
    {
        $this->isHidden = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function visible(bool | Expression | Closure $condition = true): static
    {
        return $this->hidden(match (true) {
            $condition instanceof Expression => $condition->not(),
            $condition instanceof Closure => fn (Context $context): bool => ! $this->evaluate($condition, $context),
            default => ! $condition,
        });
    }

    public function isHidden(Context $context): bool
    {
        return $this->evaluateBoolean($this->isHidden, $context);
    }

    /** @return Expression<bool> | null */
    public function getHiddenExpression(): ?Expression
    {
        return $this->isHidden instanceof Expression ? $this->isHidden : null;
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
     * @param  TValue | Expression<TValue> | Closure(mixed ...): TResult  $value
     * @param  array<string, mixed>  $parameters
     * @return ($value is Closure ? TResult : TValue)
     */
    public function evaluate(mixed $value, Context $context, array $parameters = []): mixed
    {
        return $context->evaluate($value, $this, $parameters);
    }

    /** @param bool | Expression<mixed> | Closure(mixed ...): bool $value */
    protected function evaluateBoolean(bool | Expression | Closure $value, Context $context, ?string $prop = null): bool
    {
        $result = $prop === null ? $this->evaluate($value, $context) : $context->prop($prop, $value, $this);

        if (($value instanceof Expression) && (! is_bool($result))) {
            throw new LogicException('A boolean setting expression must return a boolean.');
        }

        return (bool) $result;
    }

    abstract public function getType(): string;

    public function validate(): void {}

    /** @return array<string, mixed> */
    public function getProps(Context $context): array
    {
        return [];
    }
}

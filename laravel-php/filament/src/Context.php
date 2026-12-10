<?php

namespace Filament;

use ArrayObject;
use Closure;
use Filament\Binding\BindingScope;
use Filament\Forms\Components\Field;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Forms\State;
use Filament\Schema\Components\Component;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Http\Request;
use LogicException;
use ReflectionAttribute;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use WeakMap;

class Context
{
    /**
     * @var ArrayObject<string, array{identity: object, model: class-string, passive: bool, parent: ?BindingScope, parentRevision: int, parentResolution: int, container: string, state: array<array-key, mixed>, scope: BindingScope}>
     *
     * @internal
     */
    public ArrayObject $bindings;

    protected ?BindingScope $binding = null;

    /** @var array<string, BindingScope | null> */
    protected array $itemBindings = [];

    /** @var WeakMap<BindingScope, object> | null */
    protected ?WeakMap $recordReplacements = null;

    /** @var WeakMap<Closure, list<ReflectionParameter>> | null */
    protected static ?WeakMap $callbackParameters = null;

    /** @var Closure(string): mixed | null */
    protected ?Closure $expressionValues = null;

    /** @var array<string, array<string, mixed>> */
    protected array $expressions = [];

    public function __construct(
        public Request $request,
        public State $state = new State,
        protected string $container = '',
        protected mixed $previous = null,
    ) {
        $this->bindings = new ArrayObject;
    }

    public function getContainer(): string
    {
        return $this->container;
    }

    /** @return class-string | null */
    public function getModel(): ?string
    {
        return $this->binding?->model;
    }

    /**
     * @template TRecord of object
     *
     * @param  class-string<TRecord> | null  $model
     * @return ($model is null ? object : TRecord) | null
     */
    public function getRecord(?string $model = null): ?object
    {
        if ($this->binding === null) {
            return null;
        }
        if ($model !== null && $model !== $this->binding->model) {
            throw new LogicException('The requested record type does not match the bound model.');
        }

        return $this->recordReplacements[$this->binding] ?? $this->binding->record;
    }

    /** @param class-string | null $model */
    public function getParentRecord(?string $model = null): ?object
    {
        return $this->withBindingScope($this->binding?->parent)->getRecord($model);
    }

    public function rebind(object $record): void
    {
        if ($this->recordReplacements === null || $this->binding === null) {
            throw new LogicException('Records may only be rebound by submit handlers and writing methods with a binding.');
        }
        if (! $record instanceof $this->binding->model) {
            throw new LogicException('A replacement record must match the bound model.');
        }
        $this->recordReplacements[$this->binding] = $record;
    }

    /** @internal */
    public function getBindingScope(): ?BindingScope
    {
        return $this->binding;
    }

    /** @internal */
    public function withBindingScope(?BindingScope $scope): static
    {
        $context = clone $this;
        $context->binding = $scope;

        return $context;
    }

    /** @internal */
    public function writingRecords(): static
    {
        $context = clone $this;
        $context->recordReplacements = new WeakMap;

        return $context;
    }

    /** @internal */
    public function publishRecords(bool &$published = false): Closure
    {
        $before = [];
        foreach ($this->recordReplacements ?? [] as $scope => $record) {
            $before[] = [$scope, $scope->record, $scope->revision];
            $scope->record = $record;
            $scope->revision++;
        }
        $published = $before !== [];

        return static function () use ($before): void {
            foreach ($before as [$scope, $record, $revision]) {
                $scope->record = $record;
                $scope->revision = $revision;
            }
        };
    }

    public function get(string $path): mixed
    {
        return $this->state->get(State::relative($this->container, $path));
    }

    public function getString(string $path): string
    {
        $value = $this->get($path);

        return is_string($value) ? $value : '';
    }

    public function set(string $path, mixed $value): void
    {
        $this->state->set(State::relative($this->container, $path), $value);
    }

    public function old(): mixed
    {
        return $this->previous;
    }

    /**
     * @template TValue
     * @template TResult = mixed
     *
     * @param  TValue | Expression<TValue> | Closure(mixed ...): TResult  $value
     * @param  array<string, mixed>  $parameters
     * @return ($value is Closure ? TResult : TValue)
     */
    public function evaluate(mixed $value, ?Component $component = null, array $parameters = []): mixed
    {
        if ($value instanceof Expression) {
            return $value->evaluate($this);
        }

        if (! $value instanceof Closure) {
            return $value;
        }

        static::$callbackParameters ??= new WeakMap;
        $reflectedParameters = static::$callbackParameters[$value] ??= (new ReflectionFunction($value))->getParameters();

        if ($reflectedParameters === []) {
            return $value();
        }

        $get = null;
        $set = null;
        $named = [
            'context' => $this,
            'request' => $this->request,
            'state' => $this->state,
            'old' => $this->old(),
            'model' => $this->getModel(),
            'record' => $this->getRecord(),
            'parentRecord' => $this->getParentRecord(),
        ];
        $objects = [$this, $this->request, $this->state];
        if (($record = $this->getRecord()) !== null) {
            $objects[] = $record;
        }

        if ($component !== null) {
            $named['component'] = $component;
            $objects[] = $component;

            if ($component instanceof Field) {
                $named['value'] = $this->get($component->getName());
            }
        }

        $named = array_replace($named, $parameters);
        $arguments = [];

        foreach ($reflectedParameters as $parameter) {
            $name = $parameter->getName();

            if ($name === 'get' && ! array_key_exists($name, $named)) {
                $named[$name] = $get ??= app(Get::class, ['context' => $this]);
            } elseif ($name === 'set' && ! array_key_exists($name, $named)) {
                $named[$name] = $set ??= app(Set::class, ['context' => $this]);
            }

            if (array_key_exists($name, $named)) {
                $arguments[] = $named[$name];

                continue;
            }

            $attribute = $parameter->getAttributes(ContextualAttribute::class, ReflectionAttribute::IS_INSTANCEOF)[0] ?? null;

            if ($attribute !== null) {
                $dependency = app()->resolveFromAttribute($attribute, $parameter);
                app()->fireAfterResolvingAttributeCallbacks($parameter->getAttributes(), $dependency);
                $arguments[] = $dependency;

                continue;
            }

            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
                $class = $type->getName();

                if (is_a(Get::class, $class, true)) {
                    $arguments[] = $get ??= app(Get::class, ['context' => $this]);

                    continue;
                }

                if (is_a(Set::class, $class, true)) {
                    $arguments[] = $set ??= app(Set::class, ['context' => $this]);

                    continue;
                }

                foreach ($objects as $object) {
                    if ($object instanceof $class) {
                        $arguments[] = $object;

                        continue 2;
                    }
                }

                if ($this->getModel() !== null && is_a($this->getModel(), $class, true)) {
                    $arguments[] = $this->getRecord();

                    continue;
                }

                if (! $parameter->isDefaultValueAvailable() || app()->bound($class)) {
                    $arguments[] = app()->make($class);

                    continue;
                }
            }

            if ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
            } elseif ($parameter->isVariadic()) {
                continue;
            } else {
                throw new BindingResolutionException("Unable to resolve callback parameter [\${$name}].");
            }
        }

        return $value(...$arguments);
    }

    /**
     * @template TValue
     * @template TResult = mixed
     *
     * @param  TValue | Expression<TValue> | Closure(mixed ...): TResult  $value
     * @param  array<string, mixed>  $parameters
     * @return ($value is Closure ? TResult : TValue)
     */
    public function prop(string $name, mixed $value, ?Component $component = null, array $parameters = []): mixed
    {
        if ($value instanceof Expression) {
            $this->expressions[$name] = $value->toArray($this->container);
        } else {
            unset($this->expressions[$name]);
        }

        return ($value instanceof Closure ? $this->inside('') : $this)->evaluate($value, $component, $parameters);
    }

    /** @return array<string, array<string, mixed>> */
    public function getExpressions(): array
    {
        return $this->expressions;
    }

    public function getExpressionValue(string $path): mixed
    {
        $path = State::relative($this->container, $path);

        return $this->expressionValues === null ? $this->state->get($path) : ($this->expressionValues)($path);
    }

    /** @param Closure(string): mixed | null $values */
    public function withExpressionValues(?Closure $values): static
    {
        $context = clone $this;
        $context->expressionValues = $values;

        return $context;
    }

    /** The same request with its own copy of the state, for a component in the container at `$container`, relative to this one. */
    public function inside(string $container): static
    {
        $container = State::relative($this->container, $container);
        $context = $this->at(clone $this->state, $container)
            ->withBindingScope($this->itemBindings[$container] ?? $this->binding);
        $context->recordReplacements = null;

        return $context;
    }

    /**
     * @param  array<string, BindingScope | null>  $bindings
     *
     * @internal
     */
    public function withItemBindings(array $bindings): static
    {
        $context = clone $this;
        $context->itemBindings = $bindings;

        return $context;
    }

    public function at(State $state, string $container = '', mixed $old = null): static
    {
        $context = clone $this;
        $context->state = $state;
        $context->container = $container;
        $context->previous = $old;
        $context->expressions = [];

        return $context;
    }
}

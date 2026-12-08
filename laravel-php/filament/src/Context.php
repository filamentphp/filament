<?php

namespace Filament\Laravel;

use Closure;
use Filament\Laravel\Forms\Field;
use Filament\Laravel\Forms\Get;
use Filament\Laravel\Forms\Set;
use Filament\Laravel\Forms\State;
use Filament\Laravel\Schema\Component;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Http\Request;
use ReflectionAttribute;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use WeakMap;

class Context
{
    /** @var WeakMap<Closure, list<ReflectionParameter>> | null */
    protected static ?WeakMap $callbackParameters = null;

    public function __construct(
        public Request $request,
        public State $state = new State,
        protected string $container = '',
        protected mixed $previous = null,
    ) {}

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
     * @param  TValue | Closure(mixed ...): TResult  $value
     * @param  array<string, mixed>  $parameters
     * @return ($value is Closure ? TResult : TValue)
     */
    public function evaluate(mixed $value, ?Component $component = null, array $parameters = []): mixed
    {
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
        ];
        $objects = [$this, $this->request, $this->state];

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

    public function at(State $state, string $container = '', mixed $old = null): static
    {
        $context = clone $this;
        $context->state = $state;
        $context->container = $container;
        $context->previous = $old;

        return $context;
    }
}

<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Context;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Support\Reflector;
use LogicException;
use ReflectionAttribute;
use ReflectionFunction;

trait EvaluatesResourceCallbacks
{
    /**
     * @template TResult = mixed
     *
     * @param  Closure(mixed ...): TResult  $callback
     * @param  array<string, mixed>  $context
     * @return TResult
     */
    protected function evaluate(Closure $callback, array $context = []): mixed
    {
        $arguments = [];

        foreach (new ReflectionFunction($callback)->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (array_key_exists($name, $context)) {
                $arguments[$name] = $context[$name];

                continue;
            }

            if ($parameter->getAttributes(ContextualAttribute::class, ReflectionAttribute::IS_INSTANCEOF) !== []) {
                continue;
            }

            $class = Reflector::getParameterClassName($parameter);

            if (($name === 'user') || (($class !== null) && is_a($class, Authenticatable::class, true))) {
                $user = Context::currentUser();

                if (($name !== 'user') && ($class !== null) && (($context['record'] ?? null) instanceof $class)) {
                    if (($user === null) || ($user instanceof $class)) {
                        throw new LogicException("Ambiguous resource parameter [{$name}]. Use the parameter name [user] or [record].");
                    }

                    $arguments[$name] = $context['record'];

                    continue;
                }

                if (($user === null) && (! $parameter->allowsNull())) {
                    throw new AuthenticationException;
                }

                $arguments[$name] = $user;

                continue;
            }

            if ($class === null) {
                continue;
            }

            foreach ($context as $object) {
                if ($object instanceof $class) {
                    $arguments[$name] = $object;
                }
            }
        }

        return app()->call($callback, $arguments);
    }
}

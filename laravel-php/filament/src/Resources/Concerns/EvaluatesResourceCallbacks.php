<?php

namespace Filament\Resources\Concerns;

use Closure;
use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Support\Reflector;
use LogicException;
use ReflectionAttribute;
use ReflectionFunction;

trait EvaluatesResourceCallbacks
{
    /** @param array<string, mixed> $context */
    protected function evaluate(Closure $callback, array $context): mixed
    {
        $arguments = [];

        foreach (new ReflectionFunction($callback)->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (isset($context[$name])) {
                $arguments[$name] = $context[$name];

                continue;
            }

            $class = Reflector::getParameterClassName($parameter);

            if (($class === null) || ($parameter->getAttributes(ContextualAttribute::class, ReflectionAttribute::IS_INSTANCEOF) !== [])) {
                continue;
            }

            foreach ($context as $object) {
                if (! $object instanceof $class) {
                    continue;
                }

                if (isset($arguments[$name])) {
                    throw new LogicException("Ambiguous resource parameter [{$name}]. Use the parameter name [access] or [record].");
                }

                $arguments[$name] = $object;
            }
        }

        return app()->call($callback, $arguments);
    }
}

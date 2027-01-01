<?php

namespace Filament\Concerns;

use Closure;
use Filament\Context;
use LogicException;

/** @internal */
trait EvaluatesStringSettings
{
    /** @param array<string, mixed> $parameters */
    protected function evaluateString(string | Closure | null $setting, Context $context, array $parameters): ?string
    {
        $value = $this->evaluate($setting, $context->inside(''), $parameters);

        if (($value !== null) && (! is_string($value))) {
            throw new LogicException('A formatting setting expected a string.');
        }

        return $value;
    }
}

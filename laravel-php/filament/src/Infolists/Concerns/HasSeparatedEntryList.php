<?php

namespace Filament\Infolists\Concerns;

use Closure;
use Filament\Context;
use LogicException;

trait HasSeparatedEntryList
{
    use HasEntryList;

    protected string | Closure | null $separator = null;

    public function separator(string | Closure | null $separator = ','): static
    {
        $this->separator = $separator;

        return $this;
    }

    /** @param array<string, mixed> $parameters */
    protected function evaluateString(string | Closure | null $setting, Context $context, array $parameters): ?string
    {
        $value = $this->evaluate($setting, $context->inside(''), $parameters);

        if (($value !== null) && (! is_string($value))) {
            throw new LogicException('An entry setting expected a string.');
        }

        return $value;
    }

    protected function splitState(mixed $state, Context $context): mixed
    {
        if (is_string($state) && ($this->separator !== null)) {
            $separator = $this->evaluateString($this->separator, $context, []);

            if (($separator !== null) && ($separator !== '')) {
                return explode($separator, $state);
            }
        }

        return $state;
    }
}

<?php

namespace Filament\Infolists\Concerns;

use Closure;
use Filament\Context;

trait HasSeparatedEntryList
{
    use HasEntryList;

    protected string | Closure | null $separator = null;

    public function separator(string | Closure | null $separator = ','): static
    {
        $this->separator = $separator;

        return $this;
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

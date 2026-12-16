<?php

namespace Filament\Resources\Concerns;

use Closure;

trait CanBeRead
{
    use EvaluatesResourceCallbacks;

    protected bool | Closure $isReadable = true;

    public function readable(bool | Closure $condition = true): static
    {
        $this->isReadable = $condition;

        return $this;
    }

    public function isReadable(object $access): bool
    {
        return $this->isReadable instanceof Closure
            ? $this->evaluate($this->isReadable, ['access' => $access]) === true
            : $this->isReadable;
    }
}

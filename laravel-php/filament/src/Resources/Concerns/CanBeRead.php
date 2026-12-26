<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Inspection;

trait CanBeRead
{
    use EvaluatesResourceCallbacks;

    protected bool | Closure $isReadable = true;

    public function readable(bool | Closure $condition = true): static
    {
        $this->isReadable = $condition;

        return $this;
    }

    public function isReadable(): bool
    {
        return $this->isReadable instanceof Closure
            ? $this->evaluate($this->isReadable) === true
            : $this->isReadable;
    }

    /** @internal */
    public function isNeverReadable(): bool
    {
        return $this->isReadable === false;
    }

    /**
     * Describes the `readable()` restriction, or returns `null` when it's always denied.
     *
     * @return array<string, mixed> | null
     *
     * @internal
     */
    public function getReadableInspection(Inspection $inspection): ?array
    {
        return match ($this->isReadable) {
            true => Inspection::none(),
            false => null,
            default => $inspection->dynamic('readable() callback', $this->isReadable(...)),
        };
    }
}

<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;
use LogicException;

trait HasBrandName
{
    protected string | Closure | null $brandName = null;

    public function brandName(string | Closure | null $name): static
    {
        $this->brandName = $name;

        return $this;
    }

    public function getBrandName(): string
    {
        $name = app(Context::class)->evaluate($this->brandName);

        if (! ($name === null || is_string($name))) {
            throw new LogicException('The brand name must be a string.');
        }

        return filled($name) ? $name : config()->string('app.name');
    }
}

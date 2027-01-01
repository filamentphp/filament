<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;
use LogicException;

trait HasBrandLogo
{
    protected string | Closure | null $brandLogo = null;

    protected string | Closure | null $darkModeBrandLogo = null;

    public function brandLogo(string | Closure | null $logo): static
    {
        $this->brandLogo = $logo;

        return $this;
    }

    public function darkModeBrandLogo(string | Closure | null $logo): static
    {
        $this->darkModeBrandLogo = $logo;

        return $this;
    }

    public function getBrandLogo(): ?string
    {
        $logo = app(Context::class)->evaluate($this->brandLogo);

        if (! ($logo === null || is_string($logo))) {
            throw new LogicException('The brand logo must be a URL.');
        }

        return filled($logo) ? $logo : null;
    }

    public function getDarkModeBrandLogo(): ?string
    {
        $logo = app(Context::class)->evaluate($this->darkModeBrandLogo);

        if (! ($logo === null || is_string($logo))) {
            throw new LogicException('The dark mode brand logo must be a URL.');
        }

        return filled($logo) ? $logo : null;
    }
}

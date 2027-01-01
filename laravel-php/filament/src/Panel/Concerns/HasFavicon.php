<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;
use LogicException;

trait HasFavicon
{
    protected string | Closure | null $favicon = null;

    public function favicon(string | Closure | null $url): static
    {
        $this->favicon = $url;

        return $this;
    }

    public function getFavicon(): ?string
    {
        $url = app(Context::class)->evaluate($this->favicon);

        if (! ($url === null || is_string($url))) {
            throw new LogicException('The favicon must be a URL.');
        }

        return filled($url) ? $url : null;
    }
}

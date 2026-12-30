<?php

namespace Filament\Actions\Concerns;

use Filament\Resources\DataSource;
use Filament\Resources\Resource;
use LogicException;

trait HasSource
{
    public function source(?DataSource $source): static
    {
        if ($this->ensureRegistered !== null) {
            throw new LogicException('A registered action inherits its source from the resource.');
        }

        if ($source !== null) {
            $this->validateSource($source);
        }

        $this->records = null;
        $this->hasStandaloneSource = $source !== null;
        $this->resource = $source === null ? null : Resource::fromSource($source);

        return $this;
    }
}

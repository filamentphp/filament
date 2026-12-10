<?php

namespace Filament\Tables\Columns\Summarizers\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Builder;

trait InteractsWithTableQuery
{
    protected ?Closure $modifyQueryUsing = null;

    protected ?Builder $query = null;

    public function query(Builder | Closure | null $query): static
    {
        if ($query instanceof Builder || (! $query instanceof Closure)) {
            $this->query = $query;
        }

        if ($query instanceof Closure || (! $query instanceof Builder)) {
            $this->modifyQueryUsing = $query;
        }

        return $this;
    }

    public function getQuery(): ?Builder
    {
        return $this->query;
    }

    /**
     * @deprecated Use `hasQueryModificationCallback()` instead.
     */
    public function hasQueryModification(): bool
    {
        return $this->hasQueryModificationCallback();
    }

    public function hasQueryModificationCallback(): bool
    {
        return $this->modifyQueryUsing instanceof Closure;
    }
}

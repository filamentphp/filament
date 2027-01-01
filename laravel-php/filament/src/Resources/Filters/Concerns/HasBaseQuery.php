<?php

namespace Filament\Resources\Filters\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait HasBaseQuery
{
    protected ?Closure $modifyBaseQueryUsing = null;

    public function baseQuery(?Closure $callback): static
    {
        return $this->modifyBaseQueryUsing($callback);
    }

    public function modifyBaseQueryUsing(?Closure $callback): static
    {
        $this->modifyBaseQueryUsing = $callback;

        return $this;
    }

    /** @internal */
    public function hasBaseQueryModificationCallback(): bool
    {
        return $this->modifyBaseQueryUsing !== null;
    }

    /**
     * @internal
     *
     * @param  Builder<Model>  $query
     * @param  array<array-key, mixed>  $data
     * @return Builder<Model>
     */
    public function applyToBaseQuery(Builder $query, array $data = []): Builder
    {
        if ($this->modifyBaseQueryUsing !== null) {
            $this->evaluate($this->modifyBaseQueryUsing, ['filter' => $this, 'query' => $query, 'data' => $data, 'state' => $data]);
        }

        return $query;
    }
}

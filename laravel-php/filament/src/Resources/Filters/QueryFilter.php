<?php

namespace Filament\Resources\Filters;

use Closure;
use Filament\Forms\Components\Field;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LogicException;

/** @internal */
abstract class QueryFilter extends BaseFilter
{
    use EvaluatesResourceCallbacks;

    protected ?Closure $modifyQueryUsing = null;

    protected ?Closure $modifyBaseQueryUsing = null;

    protected ?Closure $indicateUsing = null;

    protected Indicator | string | Closure | null $indicator = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $label = null;

    abstract public function getFormField(): Field;

    public function label(string | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(): string
    {
        $label = $this->label instanceof Closure ? $this->evaluate($this->label, ['filter' => $this]) : $this->label;

        return $label ?? Str::ucfirst(str_replace(['-', '_'], ' ', Str::kebab($this->getName())));
    }

    public function indicator(Indicator | string | Closure | null $indicator): static
    {
        $this->indicator = $indicator;

        return $this;
    }

    public function indicateUsing(?Closure $callback): static
    {
        $this->indicateUsing = $callback;

        return $this;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<Indicator>
     */
    public function getIndicators(array $data): array
    {
        $callback = $this->indicateUsing ?? $this->indicator;
        $labels = $callback instanceof Closure ? $this->evaluate($callback, ['filter' => $this, 'data' => $data, 'state' => $data]) : $callback;
        $indicators = [];

        foreach (Arr::wrap($callback === null ? $this->getLabel() : $labels) as $field => $label) {
            if (blank($label)) {
                continue;
            }

            if (! is_string($label) && ! ($label instanceof Indicator)) {
                throw new LogicException('Filter indicators must be strings or indicators.');
            }

            $indicator = $label instanceof Indicator ? clone $label : Indicator::make($label);
            $indicators[] = is_string($field) ? $indicator->removeField($field) : $indicator;
        }

        return $indicators;
    }

    public function baseQuery(?Closure $callback): static
    {
        return $this->modifyBaseQueryUsing($callback);
    }

    public function modifyBaseQueryUsing(?Closure $callback): static
    {
        $this->modifyBaseQueryUsing = $callback;

        return $this;
    }

    public function hasBaseQueryModificationCallback(): bool
    {
        return $this->modifyBaseQueryUsing !== null;
    }

    /**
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

    public function query(?Closure $callback): static
    {
        return $this->modifyQueryUsing($callback);
    }

    public function modifyQueryUsing(?Closure $callback): static
    {
        $this->modifyQueryUsing = $callback;

        return $this;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<array-key, mixed>  $data
     * @return Builder<Model>
     */
    public function apply(Builder $query, array $data = []): Builder
    {
        if ($this->modifyQueryUsing !== null) {
            $this->evaluate($this->modifyQueryUsing, ['filter' => $this, 'query' => $query, 'data' => $data, 'state' => $data]);
        }

        return $query;
    }
}

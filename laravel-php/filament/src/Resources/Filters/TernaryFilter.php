<?php

namespace Filament\Resources\Filters;

use Closure;
use Filament\Forms\Components\Select;
use Filament\Localization;
use Filament\Resources\Filters\Concerns\HasBaseQuery;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TernaryFilter extends TextFilter
{
    use HasBaseQuery;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $placeholder = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $trueLabel = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $falseLabel = null;

    /** @var bool | Closure(mixed ...): (bool | null) | null */
    protected bool | Closure | null $ternaryDefaultState = null;

    protected bool $isNullable = false;

    protected ?Closure $trueQuery = null;

    protected ?Closure $falseQuery = null;

    protected ?Closure $blankQuery = null;

    public function placeholder(string | Closure | null $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function getPlaceholder(): string
    {
        $placeholder = $this->placeholder instanceof Closure ? $this->evaluate($this->placeholder, ['filter' => $this]) : $this->placeholder;

        return $placeholder ?? Localization::get('filament-tables::table.filters.select.placeholder');
    }

    public function trueLabel(string | Closure | null $trueLabel): static
    {
        $this->trueLabel = $trueLabel;

        return $this;
    }

    public function getTrueLabel(): string
    {
        $label = $this->trueLabel instanceof Closure ? $this->evaluate($this->trueLabel, ['filter' => $this]) : $this->trueLabel;

        return $label ?? Localization::get('filament-forms::components.select.boolean.true');
    }

    public function falseLabel(string | Closure | null $falseLabel): static
    {
        $this->falseLabel = $falseLabel;

        return $this;
    }

    public function getFalseLabel(): string
    {
        $label = $this->falseLabel instanceof Closure ? $this->evaluate($this->falseLabel, ['filter' => $this]) : $this->falseLabel;

        return $label ?? Localization::get('filament-forms::components.select.boolean.false');
    }

    /** Matches filled values for true and blank values for false, instead of stored booleans. */
    public function nullable(): static
    {
        $this->isNullable = true;
        $this->trueQuery = null;
        $this->falseQuery = null;
        $this->blankQuery = null;

        return $this;
    }

    /** Matches stored `true` and `false` values. Null values match neither choice. */
    public function boolean(): static
    {
        $this->isNullable = false;
        $this->trueQuery = null;
        $this->falseQuery = null;
        $this->blankQuery = null;

        return $this;
    }

    public function isNullable(): bool
    {
        return $this->isNullable;
    }

    public function queries(Closure $true, Closure $false, ?Closure $blank = null): static
    {
        $this->trueQuery = $true;
        $this->falseQuery = $false;
        $this->blankQuery = $blank;

        return $this;
    }

    /**
     * Whether `queries()` replaces the attribute's condition, making this a named filter.
     *
     * @internal
     */
    public function hasCustomQueries(): bool
    {
        return $this->trueQuery !== null;
    }

    /** @internal */
    public function hasBlankQuery(): bool
    {
        return $this->blankQuery !== null;
    }

    /** @param bool | Closure(mixed ...): (bool | null) | null $state */
    public function default(mixed $state = true): static
    {
        $this->ternaryDefaultState = $state;

        return $this;
    }

    public function getDefaultState(?Table $table = null): ?string
    {
        $state = $this->ternaryDefaultState instanceof Closure ? $this->evaluate($this->ternaryDefaultState, ['filter' => $this, 'table' => $table]) : $this->ternaryDefaultState;

        // The select holds the same text as its options.
        return match ($this->resolveValue($state)) {
            true => '1',
            false => '0',
            null => null,
        };
    }

    public function getFormField(): Select
    {
        return Select::make($this->getName())
            ->label($this->getLabel())
            ->placeholder($this->getPlaceholder())
            ->boolean($this->getTrueLabel(), $this->getFalseLabel());
    }

    public function resolveValue(mixed $value): ?bool
    {
        return match ($value) {
            true, 1, '1', 'true' => true,
            false, 0, '0', 'false' => false,
            default => null,
        };
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     *
     * @internal
     */
    public function apply(Builder $query, ?bool $value): Builder
    {
        if ($this->hasCustomQueries()) {
            $callback = match ($value) {
                true => $this->trueQuery,
                false => $this->falseQuery,
                null => $this->blankQuery,
            };

            if ($callback !== null) {
                $data = ['value' => $value];
                $this->evaluate($callback, ['filter' => $this, 'query' => $query, 'data' => $data, 'state' => $data]);
            }

            return $query;
        }

        if ($value === null) {
            return $query;
        }

        $column = $query->qualifyColumn($this->getAttribute());

        match (true) {
            ! $this->isNullable => $query->where($column, '=', $value),
            $value => $query->whereNotNull($column),
            default => $query->whereNull($column),
        };

        return $query;
    }
}

<?php

namespace Filament\Tables\Concerns;

use Closure;
use Filament\Context;
use Filament\Localization;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\BaseFilter;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\ListSearch;
use Filament\Resources\ListSelection;
use Filament\Tables\Columns\Column;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

trait CanSearchRecords
{
    protected ?bool $isSearchable = null;

    /** @var list<string | Closure> */
    protected array $extraSearchableColumns = [];

    protected ?Closure $searchUsing = null;

    protected bool | Closure $shouldSplitSearchTerms = true;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $searchPlaceholder = null;

    protected int | Closure | null $searchDebounce = null;

    protected bool | Closure $isSearchOnBlur = false;

    /** @param bool | list<string | Closure> $condition */
    public function searchable(bool | array $condition = true): static
    {
        $this->isSearchable = (bool) $condition;

        if ($condition !== true) {
            $this->extraSearchableColumns = $condition ?: [];
        }

        return $this;
    }

    public function searchUsing(?Closure $searchUsing): static
    {
        $this->searchUsing = $searchUsing;

        return $this;
    }

    public function splitSearchTerms(bool | Closure $condition = true): static
    {
        $this->shouldSplitSearchTerms = $condition;

        return $this;
    }

    public function shouldSplitSearchTerms(Context $context): bool
    {
        return $context->evaluate($this->shouldSplitSearchTerms, $this) === true;
    }

    public function searchPlaceholder(string | Closure | null $searchPlaceholder): static
    {
        $this->searchPlaceholder = $searchPlaceholder;

        return $this;
    }

    public function getSearchPlaceholder(Context $context): string
    {
        return $context->evaluate($this->searchPlaceholder, $this) ?? Localization::get('filament-tables::table.fields.search.placeholder');
    }

    public function searchDebounce(int | Closure | null $debounce): static
    {
        $this->searchDebounce = $debounce;

        return $this;
    }

    public function getSearchDebounce(Context $context): int
    {
        $milliseconds = $context->evaluate($this->searchDebounce, $this) ?? 500;

        if (! is_int($milliseconds) || $milliseconds < 0) {
            throw new LogicException('searchDebounce() must be a non-negative integer number of milliseconds.');
        }

        return $milliseconds;
    }

    public function searchOnBlur(bool | Closure $condition = true): static
    {
        $this->isSearchOnBlur = $condition;

        return $this;
    }

    public function isSearchOnBlur(Context $context): bool
    {
        return $context->evaluate($this->isSearchOnBlur, $this) === true;
    }

    private function searchCallback(Context $context, Closure $callback, ?Column $column = null): Closure
    {
        return fn (Builder $query, string $search) => $context->evaluate($callback, $this, [
            'query' => $query, 'search' => $search, 'searchQuery' => $search, 'column' => $column,
        ]);
    }

    /**
     * @param  array<string, Attribute>  $requested
     * @param  array<string, Closure | null>  $namedSorts
     * @param  list<BaseFilter>  $filters  A query builder among these can compare any related value or aggregate column.
     * @return array<string, Attribute>
     */
    private function withQueryColumns(array $requested, array $namedSorts, array $filters = []): array
    {
        $queriesRelatedValues = array_any($filters, static fn (BaseFilter $filter): bool => $filter instanceof QueryBuilder);
        $targets = $this->extraSearchableColumns;

        foreach ($this->getColumns() ?? [] as $name => $column) {
            if ($column->getSearchQuery() === null) {
                array_push($targets, ...$column->getSearchColumns());
            }

            if ($column->readsRelationship() && is_array($sort = $column->getSortQuery())) {
                array_push($targets, ...$sort);
            }

            if (($column->readsRelationship() || $column->hasAggregate()) && ($queriesRelatedValues || isset($namedSorts[$name]) || $column->hasSortSetting() || $column->getSearchColumns() || $column->getSearchQuery())) {
                $targets[] = $name;
            }
        }

        foreach ($targets as $target) {
            if (is_string($target)) {
                $requested[$target] ??= Attribute::make($target);
            }
        }

        return $requested;
    }

    /**
     * @param  array<string, Attribute>  $available
     * @param  array<array-key, mixed>  $arguments
     */
    private function resolveSearch(Context $context, ListSelection $selection, array $available, array $arguments): ListSearch
    {
        $attributes = $selection->attributes;
        $global = [];
        $individual = [];
        $split = [];
        $aggregateColumns = [];
        $columnSearches = $arguments['columnSearches'] ?? [];
        $denied = $this->records === null ? [] : array_diff_key($this->getBoundAttributes(), $attributes);
        $allowed = fn (string $name): bool => $this->records !== null
            ? ! isset($denied[$name])
            : isset($available[$name]) && (
                ($available[$name]->getAttributeCase() === ($attributes[$name] ?? null)?->getAttributeCase()) || $available[$name]->canViewAttribute()
            );

        foreach ($this->getColumns() ?? [] as $name => $column) {
            if ($column->hasAggregate()) {
                $aggregateColumns[$name] = true;
            }

            if (isset($selection->hiddenColumns[$name]) || ($column->getAttribute() !== null && ! isset($attributes[$name]))) {
                continue;
            }

            $isGlobal = $column->isGloballySearchable($context);
            $isIndividual = $column->isIndividuallySearchable($context);

            if (! $isGlobal && ! $isIndividual) {
                continue;
            }

            if (($column->getAttribute() !== null || $column->readsRelationship() || $column->hasAggregate()) && ! $allowed($name)) {
                continue;
            }

            // A visible pivot column passed its owner's check.
            if ($column->getAttribute() === null && ! $column->isPivotAttribute() && ! $column->canViewAttribute()) {
                continue;
            }

            $callback = $column->getSearchQuery();
            $targets = $callback === null ? array_filter($column->getSearchColumns(), $allowed) : [$this->searchCallback($context, $callback, $column)];

            if ($targets === []) {
                continue;
            }

            if ($isGlobal && $callback !== null) {
                // Keep the originating column for selection permission checks.
                $global[$name] = $targets[0];
            } elseif ($isGlobal) {
                array_push($global, ...$targets);
            }

            if ($isIndividual) {
                $individual[$name] = $targets;

                if (is_array($columnSearches) && isset($columnSearches[$name]) && ($override = $column->shouldSplitIndividualSearchTerms($context)) !== null) {
                    $split[$name] = $override;
                }
            }
        }

        foreach ($this->extraSearchableColumns as $target) {
            if ($target instanceof Closure) {
                $global[] = $this->searchCallback($context, $target);
            } elseif ($allowed($target)) {
                $global[] = $target;
            }
        }

        $custom = $this->searchUsing !== null || ($this->records !== null && ! $this->extraSearchableColumns);
        $enabled = $this->isSearchable !== false && ($global || ($this->isSearchable && $custom));
        $using = $this->searchUsing === null ? null : $this->searchCallback($context, $this->searchUsing);
        $splitTerms = (isset($arguments['search']) || $columnSearches) && $this->shouldSplitSearchTerms($context);

        $search = new ListSearch($global, $individual, $enabled, $splitTerms, $split, $using);
        $search->aggregateColumns = $aggregateColumns;

        return $search->resolve($arguments['search'] ?? null, $columnSearches);
    }
}

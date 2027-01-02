<?php

namespace Filament\Resources;

use Closure;
use Filament\Context;
use Filament\Resources\Filters\BaseFilter;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\QueryFilter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TernaryFilter;
use Filament\Resources\Filters\TextFilter;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use ReflectionMethod;

class RecordList
{
    use Concerns\EvaluatesResourceCallbacks;
    use Concerns\GroupsRecords;
    use Concerns\NarrowsSourceList;
    use Concerns\SummarizesRecords;

    private ?RecordList $defaults = null;

    private bool $inferredDefaults = false;

    private bool $isNarrowed = false;

    /** @var list<BaseFilter> | null */
    private ?array $inheritedFilters = null;

    /** @var list<Closure> */
    protected array $queryModifiers = [];

    /** @var list<string> | null */
    protected ?array $only = null;

    /** @var list<BaseFilter> | Closure | null */
    protected array | Closure | null $filters = null;

    /** @var list<string> | null */
    protected ?array $searchable = null;

    /** @var list<string> | null */
    protected ?array $individuallySearchable = null;

    protected bool | Closure | null $shouldSplitSearchTerms = null;

    protected ?Closure $searchUsing = null;

    /** @var list<string> | null */
    protected ?array $sorts = null;

    /** @var array<string, Closure | null> */
    protected array $sortQueries = [];

    /** @var array{string | Closure | null, string | Closure | null} | null */
    protected ?array $defaultSort = null;

    /** @var non-empty-list<positive-int> | Closure | null */
    protected array | Closure | null $paginationPageOptions = null;

    protected int | Closure | null $defaultPaginationPageOption = null;

    protected PaginationMode | Closure | null $paginationMode = null;

    public static function make(): static
    {
        return app(static::class);
    }

    public function __clone(): void
    {
        if (is_array($this->groups)) {
            $this->groups = array_map(static fn ($group) => is_string($group) ? $group : clone $group, $this->groups);
        }

        if (($this->defaultGroup[0] ?? null) instanceof Group) {
            $this->defaultGroup[0] = clone $this->defaultGroup[0];
        }

        if (is_array($this->filters)) {
            $this->filters = array_map(static fn (BaseFilter $filter): BaseFilter => clone $filter, $this->filters);
        }

        if ($this->inheritedFilters !== null) {
            $this->inheritedFilters = array_map(static fn (BaseFilter $filter): BaseFilter => clone $filter, $this->inheritedFilters);
        }

        $this->summarizers = array_map(static fn (array $summary): array => [$summary[0], clone $summary[1]], $this->summarizers);
    }

    public function modifyQueryUsing(Closure $callback): static
    {
        $this->queryModifiers[] = $callback;

        return $this;
    }

    /** @return list<Closure> */
    protected function getQueryModifiers(): array
    {
        return $this->queryModifiers;
    }

    /**
     * @return list<Closure>
     *
     * @internal
     */
    public function resolveQueryModifiers(): array
    {
        return [...($this->defaults?->resolveQueryModifiers() ?? []), ...$this->getQueryModifiers()];
    }

    /** @param list<string> | null $attributes */
    public function only(?array $attributes): static
    {
        $this->only = $attributes;

        return $this;
    }

    /** @return list<string> | null */
    public function getOnly(): ?array
    {
        // Option label lookups use this projection without selecting a page.
        if ($this->isSourceList && ($this->only !== null) && (($allowed = $this->defaults?->getOnly()) !== null)) {
            return $this->narrowChoices('attribute', $this->only, $allowed);
        }

        return $this->only ?? $this->defaults?->getOnly();
    }

    /** @param list<BaseFilter> | Closure $filters */
    public function filters(array | Closure $filters): static
    {
        $this->filters = $filters;

        return $this;
    }

    public function sort(string $name, ?Closure $query = null): static
    {
        if (blank($name) || is_numeric($name) || str_contains($name, '.')) {
            throw new LogicException('Expected a sort name.');
        }

        $this->sortQueries[$name] = $query;

        return $this;
    }

    /** @return array<string, Closure | null> */
    public function getSortQueries(): array
    {
        return $this->sortQueries + ($this->defaults?->getSortQueries() ?? []);
    }

    /** @param list<string> | null $attributes */
    public function searchable(?array $attributes): static
    {
        $this->searchable = $attributes;

        return $this;
    }

    /** @return list<string> | null */
    public function getSearchableAttributes(): ?array
    {
        return $this->searchable ?? $this->defaults?->getSearchableAttributes();
    }

    /** @param list<string> | null $attributes */
    public function individuallySearchable(?array $attributes): static
    {
        $this->individuallySearchable = $attributes;

        return $this;
    }

    /** @return list<string> */
    public function getIndividuallySearchableAttributes(): array
    {
        return $this->individuallySearchable ?? $this->defaults?->getIndividuallySearchableAttributes() ?? [];
    }

    public function splitSearchTerms(bool | Closure $condition = true): static
    {
        $this->shouldSplitSearchTerms = $condition;

        return $this;
    }

    public function shouldSplitSearchTerms(): bool
    {
        return $this->shouldSplitSearchTerms instanceof Closure
            ? $this->evaluate($this->shouldSplitSearchTerms) === true
            : ($this->shouldSplitSearchTerms ?? $this->defaults?->shouldSplitSearchTerms() ?? true);
    }

    public function searchUsing(?Closure $searchUsing): static
    {
        $this->searchUsing = $searchUsing;

        return $this;
    }

    protected function getSearchUsing(): ?Closure
    {
        return $this->searchUsing ?? $this->defaults?->getSearchUsing();
    }

    /**
     * @internal
     *
     * @param  array<string, Attribute>  $attributes
     */
    public function resolveSearch(array $attributes): ListSearch
    {
        $available = array_filter($attributes, static fn (Attribute $attribute): bool => ! str_contains($attribute->getName(), '.'));
        $source = $this->isNarrowed ? $this->defaults : $this;
        $names = $source?->getSearchableAttributes();
        $individual = $this->getIndividuallySearchableAttributes();
        $using = $this->getSearchUsing();

        $global = $names === null
            ? array_keys(array_filter($available, static fn (Attribute $attribute): bool => $attribute->isSearchable()))
            : array_intersect($names, array_keys($available));

        if ($this->isSourceList && $names !== null) {
            $inferred = $this->sourceLists()[0]->getSearchableAttributes() === null;
            $global = array_filter($global, static fn (string $name): bool => $available[$name]->allowsListSearch($inferred));
        }

        if ($this->isNarrowed && $source !== null) {
            $global = array_intersect($global, $this->searchable ?? $global);
            $individual = array_intersect($individual, $source->getIndividuallySearchableAttributes());
        }

        $targets = [];

        foreach (array_intersect($individual, array_keys($available)) as $name) {
            $targets[$name] = [$name];
        }

        return new ListSearch(array_values($global), $targets, $global !== [], $this->shouldSplitSearchTerms(), using: $using === null ? null : fn (Builder $query, string $search) => $this->evaluate($using, ['query' => $query, 'search' => $search]));
    }

    /** @param list<string> | null $sorts */
    public function sorts(?array $sorts): static
    {
        $this->sorts = $sorts;

        return $this;
    }

    /** @return list<string> | null */
    public function getSorts(): ?array
    {
        return $this->sorts ?? $this->defaults?->getSorts();
    }

    public function defaultSort(string | Closure | null $column, string | Closure | null $direction = 'asc'): static
    {
        if (is_string($direction) && ! in_array($direction, ['asc', 'desc'], true)) {
            throw new LogicException('Invalid default sort direction.');
        }

        $this->defaultSort = [$column, $direction];

        return $this;
    }

    public function paginationMode(PaginationMode | Closure | null $mode): static
    {
        $this->paginationMode = $mode;

        return $this;
    }

    public function getPaginationMode(): PaginationMode
    {
        if ($this->isSourceList && ! $this->overrides('getPaginationMode')) {
            return $this->sourcePaginationMode();
        }

        return $this->configuredPaginationMode() ?? $this->defaults?->getPaginationMode() ?? PaginationMode::Default;
    }

    private function configuredPaginationMode(): ?PaginationMode
    {
        $mode = $this->paginationMode instanceof Closure ? $this->evaluate($this->paginationMode) : $this->paginationMode;

        if (($mode !== null) && ! $mode instanceof PaginationMode) {
            throw new LogicException('Return a pagination mode or null.');
        }

        return $mode;
    }

    /** @param array<int, mixed> | Closure $condition */
    public function paginated(array | Closure $condition): static
    {
        return $this->paginationPageOptions($condition);
    }

    /** @param array<int, mixed> | Closure | null $options */
    public function paginationPageOptions(array | Closure | null $options): static
    {
        $this->paginationPageOptions = is_array($options) ? $this->validatePageOptions($options) : $options;

        return $this;
    }

    /** @internal */
    public function hasPaginationPageOptions(): bool
    {
        return $this->paginationPageOptions !== null || $this->overrides('getPaginationPageOptions') || $this->defaults?->hasPaginationPageOptions();
    }

    /** @return non-empty-list<positive-int> */
    private function validatePageOptions(mixed $options): array
    {
        if ((! is_array($options)) || ($options === [])) {
            throw new LogicException('A list needs at least one page size.');
        }

        foreach ($options as $option) {
            if ((! is_int($option)) || ($option < 1)) {
                throw new LogicException('Page sizes must be positive integers.');
            }
        }

        return array_values($options);
    }

    /** @return non-empty-list<positive-int> */
    public function getPaginationPageOptions(): array
    {
        if ($this->isSourceList && ! $this->overrides('getPaginationPageOptions')) {
            return $this->sourcePageOptions();
        }

        $options = $this->configuredPageOptions();

        if ($options === null) {
            return $this->defaults?->getPaginationPageOptions() ?? [5, 10, 25, 50];
        }

        $allowed = $this->isNarrowed ? $this->defaults?->explicitPageOptions() : null;

        return $allowed === null ? $options : $this->validatePageOptions(array_intersect($options, $allowed));
    }

    /** @return non-empty-list<positive-int> | null */
    private function configuredPageOptions(): ?array
    {
        if (! $this->paginationPageOptions instanceof Closure) {
            return $this->paginationPageOptions;
        }

        $options = $this->evaluate($this->paginationPageOptions);

        return $options === null ? null : $this->validatePageOptions($options);
    }

    /** @return non-empty-list<positive-int> | null */
    private function explicitPageOptions(): ?array
    {
        if ($this->overrides('getPaginationPageOptions')) {
            return $this->getPaginationPageOptions();
        }

        return $this->configuredPageOptions() ?? ($this->inferredDefaults ? null : $this->defaults?->explicitPageOptions());
    }

    public function defaultPaginationPageOption(int | Closure | null $option): static
    {
        if (is_int($option) && ($option < 1)) {
            throw new LogicException('The default page size must be a positive integer.');
        }

        $this->defaultPaginationPageOption = $option;

        return $this;
    }

    final public function getDefaultPaginationPageOption(): int
    {
        $options = $this->isSourceList ? $this->sourcePageOptions() : $this->validatePageOptions($this->getPaginationPageOptions());

        return $this->resolvePageSize($options, perPage: null);
    }

    protected function getConfiguredDefaultPaginationPageOption(): ?int
    {
        $option = $this->defaultPaginationPageOption;

        if ($option instanceof Closure) {
            $option = $this->evaluate($option);

            if (($option !== null) && (! is_int($option))) {
                throw new LogicException('The default page size must be an integer.');
            }
        }

        return $option ?? $this->defaults?->getConfiguredDefaultPaginationPageOption();
    }

    /** @return array{?string, 'asc' | 'desc'} */
    public function getDefaultSort(): array
    {
        if ($this->defaultSort === null) {
            return $this->defaults?->getDefaultSort() ?? [null, 'asc'];
        }

        [$column, $direction] = $this->defaultSort;
        $direction = ($direction instanceof Closure ? $this->evaluate($direction) : $direction) ?? 'asc';

        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new LogicException('Invalid default sort direction.');
        }

        if ($column instanceof Closure) {
            $column = $this->evaluate($column, ['direction' => $direction]);

            if (($column !== null) && (! is_string($column))) {
                throw new LogicException('The default sort must be a column name or null.');
            }
        }

        return [$column, $direction];
    }

    /** @internal */
    public function withDefaults(self $defaults, bool $inferred = false): static
    {
        $list = clone $this;
        $list->defaults = $defaults;
        $list->inferredDefaults = $inferred;

        // Keep edits to inherited filters on this builder without evaluating dynamic definitions.
        if (($list->filters === null) && is_array($defaults->filters ?? $defaults->inheritedFilters) && ! $defaults->overrides('getFilters')) {
            $list->inheritedFilters = array_map(static fn (BaseFilter $filter): BaseFilter => clone $filter, $defaults->getFilters());
        }

        return $list;
    }

    private function overrides(string $method): bool
    {
        return (static::class !== self::class) && (new ReflectionMethod($this, $method)->getDeclaringClass()->getName() !== self::class);
    }

    /** @internal */
    public function hasExplicitOnly(): bool
    {
        return ($this->only !== null) || $this->overrides('getOnly') || ((! $this->inferredDefaults) && $this->defaults?->hasExplicitOnly());
    }

    private function hasExplicitFilters(): bool
    {
        if (($this->filters !== null) || $this->overrides('getFilters') || ((! $this->inferredDefaults) && $this->defaults?->hasExplicitFilters())) {
            return true;
        }

        if ($this->inheritedFilters === null) {
            return false;
        }

        $defaults = $this->defaults?->getFilters();

        return array_any($this->inheritedFilters, fn ($filter, $index): bool => (array) $filter !== (array) ($defaults[$index] ?? null));
    }

    /** @internal */
    public function narrowedBy(Closure $modify, bool $forProvider = false): self
    {
        $list = ($forProvider || $this->isSourceList) ? self::make()->forSource($this) : self::make()->withDefaults($this);
        $list->isProviderOverride = $forProvider;
        $result = $this->evaluate($modify, ['list' => $list]);

        if (($result !== null) && ($result !== $list)) {
            throw new LogicException('Modify the supplied API list instead of replacing it.');
        }

        if ($list->sortQueries !== []) {
            throw new LogicException('Define named sorts on the source list. Use `sorts()` to limit them.');
        }

        if ($list->summarizers !== []) {
            throw new LogicException($list->isSourceList ? 'A data source does not support summaries.' : 'Define summaries on the source list. Use `only()` to limit them.');
        }

        if ($list->isSourceList) {
            return $list;
        }

        $list->isNarrowed = true;

        if (($list->sorts !== null) && (($allowed = $this->getSorts()) !== null)) {
            $list->sorts = array_values(array_intersect($list->sorts, $allowed));
        }

        return $list;
    }

    /**
     * @return list<string> | null
     *
     * @internal
     */
    public function getSourceOnly(): ?array
    {
        // Validate an inherited default sort before narrowing the HTTP response.
        return $this->isNarrowed ? $this->defaults?->getOnly() : $this->getOnly();
    }

    /** @return list<BaseFilter> */
    public function getFilters(): array
    {
        return $this->resolveFilters();
    }

    /**
     * @param  list<BaseFilter> | null  $source
     * @return list<BaseFilter>
     */
    private function resolveFilters(?array $source = null): array
    {
        $filters = $this->filters ?? $this->inheritedFilters;

        if (! is_array($filters)) {
            $inherited = array_map(static fn (BaseFilter $filter): BaseFilter => clone $filter, $source ?? $this->defaults?->getFilters() ?? []);
            $filters = $filters === null ? $inherited : $this->evaluate($filters, ['filters' => $inherited]);
        }

        if (! is_array($filters)) {
            throw new LogicException('List filters must be a list of filters.');
        }

        $names = [];

        foreach ($filters as $filter) {
            if ((! $filter instanceof BaseFilter) || ($filter->getName() === '') || isset($names[$filter->getName()])) {
                throw new LogicException('List filters must have unique, non-empty names.');
            }

            $names[$filter->getName()] = true;
        }

        return array_values($filters);
    }

    /**
     * @return array{list<BaseFilter>, array<string, BaseFilter>}
     */
    private function selectionFilters(): array
    {
        if ($this->isSourceList) {
            return [$this->sourceFilters(), []];
        }

        if ((! $this->isNarrowed) || (($this->filters ?? $this->inheritedFilters) === null) || (! $this->defaults?->hasExplicitFilters())) {
            return [$this->getFilters(), []];
        }

        $sources = $this->defaults->getFilters();
        $allowed = [];

        foreach ($sources as $filter) {
            $allowed[$filter->getName()] = $filter;
        }

        $restricted = [];
        $comparisons = [];

        foreach ($this->resolveFilters($sources) as $filter) {
            $source = $allowed[$filter->getName()] ?? null;

            if (($source === null) || ($source->getAttribute() !== $filter->getAttribute())) {
                continue;
            }

            if (($source instanceof TernaryFilter) !== ($filter instanceof TernaryFilter)) {
                continue;
            }

            // A named condition keeps the resource list's definition, as a `Filter` does.
            if ($source instanceof TernaryFilter && $filter instanceof TernaryFilter && ($source->hasCustomQueries() || $filter->hasCustomQueries() || $source->hasBaseQueryModificationCallback() || $filter->hasBaseQueryModificationCallback())) {
                $restricted[] = $source;

                continue;
            }

            if ($source instanceof TernaryFilter && $filter instanceof TernaryFilter && ($source->isNullable() !== $filter->isNullable())) {
                continue;
            }

            if ($source instanceof QueryFilter || $filter instanceof QueryFilter) {
                if (($source instanceof Filter && $filter instanceof Filter) || ($source instanceof QueryBuilder && $filter instanceof QueryBuilder)) {
                    $restricted[] = $source;
                }

                continue;
            }

            if (($source instanceof SelectFilter) && ($filter instanceof SelectFilter)) {
                [$source, $filter] = $source->shareOptionsWith($filter);
            }

            $comparisons[$source->getName()] = $source;
            $restricted[] = $filter;
        }

        return [$restricted, $comparisons];
    }

    /** @param non-empty-list<positive-int> $options */
    private function resolvePageSize(array $options, ?int $perPage): int
    {
        $default = $this->getConfiguredDefaultPaginationPageOption() ?? (in_array(10, $options, true) ? 10 : $options[0]);

        if (! in_array($default, $options, true)) {
            throw new LogicException('The default page size must be one of the permitted page sizes.');
        }

        if (($perPage !== null) && ! in_array($perPage, $options, true)) {
            throw new InvalidSelection('perPage');
        }

        return $perPage ?? $default;
    }

    /**
     * Resolve independent filters before the model scopes determine which attributes are visible.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string> | bool  $useDefaults
     *
     * @internal
     */
    public function prepareFilters(array $filters, ?Context $tableContext = null, array | bool $useDefaults = false): ListFilters
    {
        [$definitions, $comparisons] = $this->selectionFilters();
        $prepared = new ListFilters($definitions, $comparisons, $filters, $tableContext, $useDefaults);

        foreach ($definitions as $filter) {
            if ($filter instanceof Filter) {
                $prepared->resolve($filter);
            }
        }

        return $prepared;
    }

    /**
     * @param  array<string, Attribute>  $attributes
     * @param  array<string, mixed> | ListFilters  $filters
     * @param  list<string> | null  $only
     * @param  array<string, true>  $declared
     * @param  array<string, string>  $columnSearches
     * @param  (Closure(array<string, Attribute>): array<string, Attribute>) | null  $groupAttributes
     * @param  array<string, Closure(bool=, ?string=): Builder<Model>>  $related
     *
     * @internal
     */
    public function select(
        array $attributes,
        array | ListFilters $filters,
        ?string $sort,
        string $direction,
        int $page,
        ?int $perPage,
        ?array $only = null,
        ?Table $table = null,
        bool $describe = false,
        ?Context $tableContext = null,
        ?Model $model = null,
        bool $fromApi = false,
        array $declared = [],
        ?string $search = null,
        array $columnSearches = [],
        ?string $grouping = null,
        ?string $groupingDirection = null,
        ?Closure $groupAttributes = null,
        bool $forOptions = false,
        array $related = [],
    ): ListSelection {
        $options = $this->isSourceList ? $this->sourcePageOptions() : $this->validatePageOptions($this->getPaginationPageOptions());
        $perPage = $this->resolvePageSize($options, $perPage);

        if (($page < 1) || ($page > intdiv(PHP_INT_MAX, $perPage))) {
            throw new InvalidSelection('page');
        }

        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new InvalidSelection('direction');
        }

        $queries = $this->getSortQueries();
        $columns = $table?->getColumns() ?? [];
        $relatedSorts = [];
        $hiddenColumns = $table && $tableContext ? $table->getHiddenColumns($tableContext) : [];

        foreach ($columns as $name => $column) {
            if (($query = $column->getSortQuery()) !== null) {
                $queries[$name] = $query;

                if ($column->readsRelationship() && is_array($query)) {
                    $relatedSorts[$name] = $query;
                }
            } elseif ($column->hasSortSetting() && ! isset($queries[$name]) && ($column->readsRelationship() || $column->hasAggregate())) {
                $queries[$name] = $relatedSorts[$name] = [$name];
            }
        }

        $defaultSort = null;

        if (($sort === null) || ($only !== null) || $this->isNarrowed || $this->isSourceList) {
            [$defaultSort, $defaultDirection] = $this->getDefaultSort();

            if (! $this->isSourceList && ($defaultSort !== null) && ! isset($attributes[$defaultSort]) && ! array_key_exists($defaultSort, $queries)) {
                throw new InvalidArgumentException('Invalid default sort.');
            }
        }

        if ($this->isSourceList) {
            $declared += array_fill_keys(array_keys($attributes), true);
        }

        // The caller can't list, sort or filter by an attribute they may not view without a record.
        $attributes = array_filter($attributes, static fn (Attribute $attribute): bool => $attribute->canViewAttribute());

        if ($this->isSourceList) {
            // Select options use numbered lookups even for cursor lists.
            $mode = $forOptions ? PaginationMode::Simple : $this->sourcePaginationMode();
            $sourceSorts = $this->validateSourceCapabilities($attributes, $declared, $queries, $defaultSort, $mode, $columns, $table);

            if (($listOnly = $this->getOnly()) !== null) {
                $attributes = array_intersect_key($attributes, array_flip($listOnly));
            }
        } else {
            $mode = $this->getPaginationMode();
        }

        if ($only !== null) {
            $attributes = array_intersect_key($attributes, array_flip($only));
        }

        if ($this->isNarrowed && ($this->only !== null)) {
            $attributes = array_intersect_key($attributes, array_flip($this->only));
        }

        $sorts = [];
        $allowed = $this->getSorts();
        $attributeSorts = array_diff_key($attributes, $queries, $hiddenColumns);

        foreach ($queries as $name => $query) {
            $column = $columns[$name] ?? null;
            $bound = isset($declared[$name]) || ($column?->getAttribute() !== null);
            $readable = $column && ($column->readsRelationship() || $column->hasAggregate())
                ? isset($related[$name]) && ! array_diff($relatedSorts[$name] ?? [], array_keys($related))
                : ! $bound || isset($attributes[$name]);

            if (! $readable || ($table && $column && ! $column->allowsCustomSort($table))) {
                unset($queries[$name]);

                continue;
            }

            if (($mode === PaginationMode::Cursor) && (($model === null) || isset($relatedSorts[$name]) || ! is_array($query) || (count($query) !== 1))) {
                if (($sort === null) && ($defaultSort === $name)) {
                    throw new InvalidArgumentException('Cursor pagination requires a single sort column.');
                }

                unset($queries[$name]);

                continue;
            }

            if (($model !== null) && ($query === null)) {
                throw new LogicException("Model sort [{$name}] needs a query.");
            }

            if (! isset($hiddenColumns[$name]) && (($allowed === null) || in_array($name, $allowed, true))) {
                $sorts[] = $name;
            }
        }

        if ($describe || ($tableContext !== null) || ($sort !== null)) {
            foreach ($attributeSorts as $attribute) {
                $name = $attribute->getName();
                $column = $columns[$name] ?? null;

                if ((! $describe) && (($tableContext === null) ? ($sort !== $name) : ($column === null))) {
                    continue;
                }

                if ((($allowed === null) || in_array($name, $allowed, true)) && ($sourceSorts[$name] ?? $attribute->isSortable($column, $table)) && (($tableContext === null) || ($table && $column?->allowsSort($attribute, $table)))) {
                    $sorts[] = $name;
                }
            }
        }

        if ($sort === null) {
            [$sort, $direction] = (($defaultSort !== null) && ! isset($attributes[$defaultSort]) && ! array_key_exists($defaultSort, $queries)) ? [null, 'asc'] : [$defaultSort, $defaultDirection];
        } elseif (! in_array($sort, $sorts, true)) {
            throw new InvalidSelection('sort');
        }

        $available = [];
        $prepared = $filters instanceof ListFilters ? $filters : $this->prepareFilters($filters, $tableContext);
        $filters = $prepared->input;
        $comparisons = $prepared->comparisons;

        foreach ($prepared->definitions as $filter) {
            if ($filter instanceof QueryBuilder) {
                $filter = $filter->forAttributes($attributes, $model, $related);

                if ($filter !== null) {
                    $available[$filter->getName()] = $filter;
                }

                continue;
            }

            if ($this->isSourceList && ! $filter instanceof Filter && ! isset($declared[$filter->getAttribute()])) {
                throw new LogicException("Filter [{$filter->getName()}] must use a data source attribute.");
            }

            // A filter built from an attribute also needs the caller to view it without a record, even with custom queries. A
            // relationship filter isn't one attribute, so it checks each related record instead.
            $isAvailable = ($filter instanceof Filter)
                || (($filter instanceof SelectFilter) && $filter->hasRelationship())
                || ($filter instanceof TernaryFilter && $filter->hasCustomQueries() && $filter->canViewAttribute())
                || (isset($attributes[$filter->getAttribute()]) && ((! $filter instanceof TextFilter) || $filter->canViewAttribute()));

            if ($isAvailable) {
                $name = $filter->getName();

                if ($prepared->usesDefault($name) && ($tableContext !== null) && ($filter instanceof TextFilter) && (($default = $filter->getDefaultState($table)) !== null)) {
                    $filters[$name] = $default;
                }

                if ($filter instanceof SelectFilter) {
                    $filter = $filter->forSelection($model, resolveOptions: ($tableContext !== null) && isset($filters[$name]));
                }

                if (($comparisons[$name] ?? null) instanceof SelectFilter) {
                    $comparisons[$name] = $comparisons[$name]->forSelection($model, resolveOptions: false);
                }

                $available[$name] = $filter;
            }
        }

        $values = [];

        foreach ($filters as $name => $input) {
            $filter = $available[$name] ?? null;

            if ($filter instanceof Filter) {
                if (isset($prepared->values[$name])) {
                    $values[$name] = $prepared->values[$name];
                }

                continue;
            }

            try {
                if ($filter instanceof QueryBuilder) {
                    // Associative decoding loses the distinction between JSON objects and lists.
                    $wire = data_get($tableContext?->wireRequest, ['arguments', 'filters', $name]);

                    if ($fromApi) {
                        $wire = is_string($input) ? json_decode($input) : null;
                        $input = is_string($input) ? json_decode($input, true) : null;
                    }

                    $value = $filter->resolveValue($input, wire: $wire);

                    if (! $fromApi && $wire !== null) {
                        $filters[$name] = $wire;
                    }
                } else {
                    $value = $filter?->resolveValue($input);
                }
            } catch (ValidationException $exception) {
                $prepared->validationFailed($name, $input, $exception);

                continue;
            }

            if (($value !== null) && isset($comparisons[$name])) {
                $value = $comparisons[$name]->resolveValue($input);
            }

            if ($value === null) {
                if ($prepared->usesDefault($name) && ($filter instanceof SelectFilter)) {
                    continue;
                }

                throw new InvalidSelection('filters.' . $name);
            }

            // The table's select holds the same text as its options.
            if (is_bool($value) && ($filter instanceof TernaryFilter)) {
                $filters[$name] = $value ? '1' : '0';
            }

            $values[$name] = $value;
        }

        $selection = new ListSelection($attributes, $available, $values, $sorts, $sort, $direction, $options, $perPage, $comparisons, array_intersect_key($filters, $values), $prepared->schemas, $prepared->drafts, $mode);
        $selection->hiddenColumns = $hiddenColumns;

        if (! $forOptions) {
            $this->selectGrouping($selection, $grouping, $groupingDirection, $groupAttributes, $only, $declared);
        }

        if (isset($relatedSorts[$sort])) {
            $targets = $relatedSorts[$sort];
            $selection->sortQuery = static function (Builder $builder) use ($related, $targets, $direction): void {
                foreach ($targets as $target) {
                    $builder->orderBy($related[$target](true), $direction);
                }
            };
        } elseif (($query = $queries[$sort] ?? null) !== null) {
            $column = $columns[$sort] ?? null;
            $selection->sortQuery = is_array($query) ? $query : fn (Builder $builder) => $this->evaluate($query, ['query' => $builder, 'direction' => $direction, 'column' => $column, 'table' => $table]);
        }

        if (($search !== null) || $columnSearches || ($describe && $fromApi)) {
            $selection->search = $this->resolveSearch($attributes)->resolve($search, $columnSearches, $fromApi ? 'searchTerm' : 'search');
        }

        return $selection;
    }
}

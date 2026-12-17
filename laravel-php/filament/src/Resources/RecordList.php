<?php

namespace Filament\Resources;

use Closure;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Tables\Columns\Column;
use InvalidArgumentException;
use LogicException;

class RecordList
{
    use Concerns\EvaluatesResourceCallbacks;

    private ?RecordList $defaults = null;

    /** @var list<Closure> */
    protected array $queryModifiers = [];

    /** @var list<string> | null */
    protected ?array $only = null;

    /** @var list<Filter> | Closure | null */
    protected array | Closure | null $filters = null;

    /** @var list<string> | null */
    protected ?array $sorts = null;

    /** @var array{string | Closure | null, string | Closure | null} | null */
    protected ?array $defaultSort = null;

    /** @var non-empty-list<positive-int> | Closure | null */
    protected array | Closure | null $paginationPageOptions = null;

    protected int | Closure | null $defaultPaginationPageOption = null;

    public static function make(): static
    {
        return app(static::class);
    }

    public function __clone(): void
    {
        if (is_array($this->filters)) {
            $this->filters = array_map(static fn (Filter $filter): Filter => clone $filter, $this->filters);
        }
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
        return $this->only ?? $this->defaults?->getOnly();
    }

    /** @param list<Filter> | Closure $filters */
    public function filters(array | Closure $filters): static
    {
        $this->filters = $filters;

        return $this;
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
        $options = $this->paginationPageOptions;

        if ($options instanceof Closure) {
            $options = $this->evaluate($options);

            if ($options !== null) {
                return $this->validatePageOptions($options);
            }
        }

        return $options ?? $this->defaults?->getPaginationPageOptions() ?? [5, 10, 25, 50];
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
        return $this->resolvePageSize($this->validatePageOptions($this->getPaginationPageOptions()), null);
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
    public function withDefaults(RecordList $defaults): static
    {
        $list = clone $this;
        $list->defaults = $defaults;

        // Keep edits to inherited filters on this builder without evaluating dynamic definitions.
        if (($list->filters === null) && is_array($defaults->filters)) {
            $list->filters = array_map(static fn (Filter $filter): Filter => clone $filter, $defaults->getFilters());
        }

        return $list;
    }

    /** @return list<Filter> */
    public function getFilters(): array
    {
        $filters = $this->filters;

        if (! is_array($filters)) {
            $inherited = array_map(static fn (Filter $filter): Filter => clone $filter, $this->defaults?->getFilters() ?? []);
            $filters = $filters === null ? $inherited : $this->evaluate($filters, ['filters' => $inherited]);
        }

        if (! is_array($filters)) {
            throw new LogicException('List filters must be a list of filters.');
        }

        $names = [];

        foreach ($filters as $filter) {
            if ((! $filter instanceof Filter) || ($filter->getName() === '') || isset($names[$filter->getName()])) {
                throw new LogicException('List filters must have unique, non-empty names.');
            }

            $names[$filter->getName()] = true;
        }

        return array_values($filters);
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
     * @param  array<string, Attribute>  $attributes
     * @param  array<string, mixed>  $filters
     * @param  list<string> | null  $only
     * @param  array<string, Column> | null  $columns
     *
     * @internal
     */
    public function select(
        array $attributes,
        array $filters,
        ?string $sort,
        string $direction,
        int $page,
        ?int $perPage,
        ?array $only = null,
        ?array $columns = null,
        bool $includeAllSorts = false,
    ): ListSelection {
        $options = $this->validatePageOptions($this->getPaginationPageOptions());
        $perPage = $this->resolvePageSize($options, $perPage);

        if (($page < 1) || ($page > intdiv(PHP_INT_MAX, $perPage))) {
            throw new InvalidSelection('page');
        }

        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new InvalidSelection('direction');
        }

        if (($sort === null) || ($only !== null)) {
            [$defaultSort, $defaultDirection] = $this->getDefaultSort();

            if (($defaultSort !== null) && ! isset($attributes[$defaultSort])) {
                throw new InvalidArgumentException('Invalid default sort.');
            }
        }

        if ($only !== null) {
            $attributes = array_intersect_key($attributes, array_flip($only));
        }

        $sorts = [];

        if ($includeAllSorts || ($columns !== null) || ($sort !== null)) {
            $allowed = $this->getSorts();

            foreach ($attributes as $attribute) {
                $name = $attribute->getName();

                if ((! $includeAllSorts) && (($columns === null) ? ($sort !== $name) : ! isset($columns[$name]))) {
                    continue;
                }

                if ((($allowed === null) || in_array($name, $allowed, true)) && $attribute->isSortable() && (($columns === null) || $columns[$name]->allowsSort($attribute))) {
                    $sorts[] = $name;
                }
            }
        }

        if ($sort === null) {
            [$sort, $direction] = (($defaultSort !== null) && ! isset($attributes[$defaultSort])) ? [null, 'asc'] : [$defaultSort, $defaultDirection];
        } elseif (! in_array($sort, $sorts, true)) {
            throw new InvalidSelection('sort');
        }

        $available = [];

        foreach ($this->getFilters() as $filter) {
            if (isset($attributes[$filter->getAttribute()])) {
                if (($columns !== null) && isset($filters[$filter->getName()]) && ($filter instanceof SelectFilter)) {
                    $filter = (clone $filter)->options($filter->getOptions());
                }
                $available[$filter->getName()] = $filter;
            }
        }

        $values = [];

        foreach ($filters as $name => $value) {
            $filter = $available[$name] ?? null;
            $value = $filter?->resolveValue($value);

            if ($value === null) {
                throw new InvalidSelection('filters.' . $name);
            }

            $values[$name] = $value;
        }

        return new ListSelection($attributes, $available, $values, $sorts, $sort, $direction, $options, $perPage);
    }
}

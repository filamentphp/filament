<?php

namespace Filament\Resources;

use Closure;
use Filament\Resources\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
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

    /** @var array{?string, 'asc' | 'desc'} | null */
    protected ?array $defaultSort = null;

    /** @var non-empty-list<positive-int> | null */
    protected ?array $paginationPageOptions = null;

    public static function make(): static
    {
        return app(static::class);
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

    public function defaultSort(?string $column, string $direction = 'asc'): static
    {
        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new LogicException('Invalid default sort direction.');
        }

        $this->defaultSort = [$column, $direction];

        return $this;
    }

    /** @param list<int> $options */
    public function paginated(array $options): static
    {
        foreach ($options as $option) {
            if ($option < 1) {
                throw new LogicException('Page sizes must be positive.');
            }
        }

        if ($options === []) {
            throw new LogicException('A list needs at least one page size.');
        }

        $this->paginationPageOptions = $options;

        return $this;
    }

    /** @return non-empty-list<positive-int> */
    public function getPaginationPageOptions(): array
    {
        return $this->paginationPageOptions ?? $this->defaults?->getPaginationPageOptions() ?? [5, 10, 25, 50];
    }

    /** @return array{?string, 'asc' | 'desc'} */
    public function getDefaultSort(): array
    {
        return $this->defaultSort ?? $this->defaults?->getDefaultSort() ?? [null, 'asc'];
    }

    /** @internal */
    public function withDefaults(RecordList $defaults): static
    {
        $list = clone $this;
        $list->defaults = $defaults;

        return $list;
    }

    /** @return list<Filter> */
    public function getFilters(object $access): array
    {
        $filters = $this->filters ?? $this->defaults?->getFilters($access) ?? [];

        if ($filters instanceof Closure) {
            $filters = $this->evaluate($filters, [
                'access' => $access,
                'filters' => array_map(static fn (Filter $filter): Filter => clone $filter, $this->defaults?->getFilters($access) ?? []),
            ]);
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

    /** @internal */
    public function getPageSize(int $page, ?int $perPage): int
    {
        $options = $this->getPaginationPageOptions();
        $perPage ??= in_array(10, $options, true) ? 10 : $options[0];

        if ((! in_array($perPage, $options, true)) || ($page < 1) || ($page > intdiv(PHP_INT_MAX, $perPage))) {
            throw new InvalidArgumentException('Invalid page or page size.');
        }

        return $perPage;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<string, Attribute>  $attributes
     * @param  array<string, mixed>  $filters
     *
     * @internal
     */
    public function apply(Builder $query, object $access, array $attributes, array $filters, ?string $sort, string $direction): void
    {
        $available = [];

        foreach ($this->getFilters($access) as $filter) {
            if (isset($attributes[$filter->getAttribute()])) {
                $available[$filter->getName()] = $filter;
            }
        }

        foreach ($filters as $name => $value) {
            $filter = $available[$name] ?? null;
            $value = $filter?->resolveValue($value);

            if ($value === null) {
                throw new InvalidArgumentException('Invalid filter.');
            }

            $query->where($query->qualifyColumn($filter->getAttribute()), '=', $value);
        }

        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException('Invalid sort.');
        }

        if ($sort === null) {
            [$sort, $direction] = $this->getDefaultSort();
        } else {
            $sorts = $this->getSorts();

            if ((! isset($attributes[$sort])) || (! $attributes[$sort]->isSortable($access)) || (($sorts !== null) && (! in_array($sort, $sorts, true)))) {
                throw new InvalidArgumentException('Invalid sort.');
            }
        }

        if ($sort !== null) {
            if (! isset($attributes[$sort])) {
                throw new InvalidArgumentException('Invalid sort.');
            }

            $query->orderBy($query->qualifyColumn($sort), $direction);
        }

        if ($sort !== $query->getModel()->getKeyName()) {
            $query->orderBy($query->getModel()->getQualifiedKeyName(), $direction);
        }
    }
}

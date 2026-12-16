<?php

namespace Filament\Resources;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

class ListRead extends Read
{
    /** @var list<array{string, scalar}> */
    protected array $conditions = [];

    /** @var list<string> */
    protected array $filters = [];

    /** @var list<string> */
    protected array $sorts = [];

    protected ?string $defaultSort = null;

    /** @var 'asc' | 'desc' */
    protected string $defaultSortDirection = 'asc';

    /** @var non-empty-list<positive-int> */
    protected array $paginationPageOptions = [5, 10, 25, 50];

    public function where(string $column, string | int | float | bool $value): static
    {
        $this->conditions[] = [$column, $value];

        return $this;
    }

    /** @param list<string> $filters */
    public function filters(array $filters): static
    {
        $this->filters = $filters;

        return $this;
    }

    /** @param list<string> $sorts */
    public function sorts(array $sorts): static
    {
        $this->sorts = $sorts;

        return $this;
    }

    public function defaultSort(?string $column, string $direction = 'asc'): static
    {
        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new LogicException('Invalid default sort direction.');
        }

        $this->defaultSort = $column;
        $this->defaultSortDirection = $direction;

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

    /** @internal */
    public function getPageSize(int $page, ?int $perPage): int
    {
        $perPage ??= in_array(10, $this->paginationPageOptions, true) ? 10 : $this->paginationPageOptions[0];

        if ((! in_array($perPage, $this->paginationPageOptions, true)) || ($page < 1) || ($page > intdiv(PHP_INT_MAX, $perPage))) {
            throw new InvalidArgumentException('Invalid page or page size.');
        }

        return $perPage;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<string>  $attributes
     * @param  array<string, mixed>  $filters
     *
     * @internal
     */
    public function apply(Builder $query, array $attributes, array $filters, ?string $sort, string $direction): void
    {
        foreach ($this->conditions as [$column, $value]) {
            $query->where($query->qualifyColumn($column), '=', $value);
        }

        foreach ($filters as $column => $value) {
            if ((! is_scalar($value)) || (! in_array($column, $this->filters, true)) || (! in_array($column, $attributes, true))) {
                throw new InvalidArgumentException('Invalid filter.');
            }

            $query->where($query->qualifyColumn($column), '=', $value);
        }

        if ((! in_array($direction, ['asc', 'desc'], true)) || (($sort !== null) && (! in_array($sort, $this->sorts, true)))) {
            throw new InvalidArgumentException('Invalid sort.');
        }

        if ($sort === null) {
            $sort = $this->defaultSort;
            $direction = $this->defaultSortDirection;
        }

        if ($sort !== null) {
            if (! in_array($sort, $attributes, true)) {
                throw new InvalidArgumentException('Invalid sort.');
            }

            $query->orderBy($query->qualifyColumn($sort), $direction);
        }

        if ($sort !== $query->getModel()->getKeyName()) {
            $query->orderBy($query->getModel()->getQualifiedKeyName(), $direction);
        }
    }
}

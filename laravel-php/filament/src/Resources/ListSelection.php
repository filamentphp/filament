<?php

namespace Filament\Resources;

use Closure;
use Filament\Context;
use Filament\Resources\Filters\BaseFilter;
use Filament\Resources\Filters\QueryBuilder as QueryBuilderFilter;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Grouping\Group;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Crypt;
use LogicException;

/**
 * @internal
 *
 * @phpstan-type Pagination array{page: int, perPage: int, total: int} | array{page: int, perPage: int, hasMore: bool} | array{perPage: int, previousCursor: ?string, nextCursor: ?string}
 */
class ListSelection
{
    /** @var array<string, Group> */
    public array $groups = [];

    public ?Group $grouping = null;

    /** @var 'asc' | 'desc' */
    public string $groupingDirection = 'asc';

    /** @var array<string, Attribute> */
    public array $groupingInputs = [];

    public bool $fixedGrouping = false;

    /** @var non-empty-list<string> | Closure | null */
    public array | Closure | null $sortQuery = null;

    /** @var array<string, array<string, true>> */
    public array $columnInputs = [];

    /** @var array<string, Attribute> */
    public array $columnViewRules = [];

    /** @var array<string, true> */
    public array $hiddenColumns = [];

    /** @var array<string, array{string, string, string, ?Closure}> */
    public array $aggregates = [];

    /** @var array<string, true> */
    public array $pivotColumns = [];

    private string $cursorScope;

    /** @internal */
    public bool $hasDuplicateLinks = false;

    /** @var array<array-key, int | string> */
    public array $relatedKeys = [];

    public ?ListSearch $search = null;

    /** @var array<string, mixed> The summary props of a rendered table page. */
    public array $summaries = [];

    /** @var array<string, Summarizer> The summaries an API read may request, keyed by ID. */
    public array $summarizers = [];

    /** @var array<'all' | 'page' | 'groups', list<string>> The IDs an API read may request for each scope. */
    public array $summaryScopes = [];

    /** @return array{grouping?: string, groupingDirection?: string} */
    public function dataGrouping(): array
    {
        return $this->grouping === null ? [] : ['grouping' => $this->grouping->getId(), 'groupingDirection' => $this->groupingDirection];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{id: string, key: ?string, title: string, description?: string} | null
     */
    public function describeGroup(int | string $key, array $values): ?array
    {
        return $this->grouping?->describe(app(Record::class, [
            'key' => $key,
            'attributes' => array_intersect_key($values, $this->groupingInputs),
        ]), $this->groupingInputs[$this->grouping->getColumn()]);
    }

    /**
     * @param  array<string, Attribute>  $attributes
     * @param  array<string, BaseFilter>  $filters
     * @param  array<string, scalar | array<array-key, mixed>>  $values
     * @param  array<string, mixed>  $appliedFilters
     * @param  array<string, mixed>  $filterDrafts
     * @param  array<string, list<array<string, mixed>>>  $filterForms
     * @param  list<string>  $sorts
     * @param  'asc' | 'desc'  $direction
     * @param  non-empty-list<positive-int>  $pageOptions
     * @param  array<string, BaseFilter>  $sourceFilters
     */
    public function __construct(
        public array $attributes,
        public array $filters,
        public array $values,
        public array $sorts,
        public ?string $sort,
        public string $direction,
        public array $pageOptions,
        public int $perPage,
        public array $sourceFilters,
        public array $appliedFilters,
        public array $filterForms,
        public array $filterDrafts,
        public PaginationMode $paginationMode,
    ) {}

    /**
     * The validated filter values, with the rule descriptions that data sources other than models apply.
     *
     * @return array<string, mixed>
     */
    public function describedValues(): array
    {
        $values = $this->values;

        foreach ($values as $name => $value) {
            if ((($this->filters[$name] ?? null) instanceof QueryBuilderFilter) && is_array($value)) {
                $values[$name] = $this->filters[$name]->describe($value);
            }
        }

        return $values;
    }

    /** @return array<string, string> */
    public function filterAttributes(): array
    {
        return array_map(static fn (BaseFilter $filter): string => $filter->getAttribute(), $this->filters);
    }

    /** @return array{}|array{search: ?string, columnSearches: array<string, string>} */
    public function appliedSearch(): array
    {
        $columns = $this->search->columnSearches ?? [];

        if ($this->search?->search === null && ! $columns) {
            return [];
        }

        ksort($columns);

        return ['search' => $this->search?->search, 'columnSearches' => $columns];
    }

    /** @param Builder<Model> $query */
    public static function restrictToKeys(Builder $query, QueryBuilder $keys, PaginationMode $mode): void
    {
        $model = $query->getModel();
        $key = $model->getQualifiedKeyName();

        if ($mode === PaginationMode::Default) {
            $query->whereIn($key, $keys);

            return;
        }

        // Probe the scope for each candidate instead of collecting all its keys before the page limit.
        $alias = str_ends_with(strtolower($model->getTable()), 'filament_keys') ? 'filament_scope' : 'filament_keys';
        $query->whereExists($keys->newQuery()->fromSub($keys, $alias)->whereColumn($alias . '.' . $model->getKeyName(), $key));
    }

    /** @param array<array-key, mixed> $source */
    public function resolveCursor(array $source, int $page, ?string $cursor): ?Cursor
    {
        if ($this->paginationMode !== PaginationMode::Cursor) {
            if ($cursor !== null) {
                throw new InvalidSelection('cursor');
            }

            return null;
        }

        if ($page !== 1) {
            throw new InvalidSelection('page');
        }

        $filters = $this->values;
        ksort($filters);
        $user = Context::currentUser();
        $this->cursorScope = hash('sha256', serialize([
            $source, request()->route('filamentPanel'), app(Context::class, ['request' => request()])->getTenantIdentity(),
            $user === null ? null : [$user::class, $user->getAuthIdentifier()],
            is_array($this->sortQuery) ? [$this->sort, $this->sortQuery[0]] : $this->sort,
            $this->direction, $this->perPage, $filters, $this->appliedSearch(),
            ...($this->hasDuplicateLinks ? ['links'] : []),
        ]));

        if ($cursor === null) {
            return null;
        }

        try {
            $encoded = Cursor::fromEncoded($cursor);
            $token = $encoded?->toArray()['token'] ?? null;

            if (! is_string($token) || ($encoded->encode() !== $cursor)) {
                throw new InvalidSelection('cursor');
            }

            $payload = json_decode(Crypt::decryptString($token), true);
        } catch (DecryptException) {
            throw new InvalidSelection('cursor');
        }

        if (! is_array($payload) || (($payload['scope'] ?? null) !== $this->cursorScope) || ! is_string($payload['position'] ?? null)) {
            throw new InvalidSelection('cursor');
        }

        $position = Cursor::fromEncoded($payload['position']);

        if (($position === null) || ($position->pointsToNextItems() !== $encoded->pointsToNextItems())) {
            throw new InvalidSelection('cursor');
        }

        return $position;
    }

    /** @return ($cursor is null ? null : Cursor) */
    public function protectCursor(?Cursor $cursor): ?Cursor
    {
        if ($cursor === null) {
            return null;
        }

        $token = Crypt::encryptString(json_encode(['scope' => $this->cursorScope, 'position' => $cursor->encode()], JSON_THROW_ON_ERROR));

        return new Cursor(['token' => $token], $cursor->pointsToNextItems());
    }

    /**
     * @param Paginator<*, *> | CursorPaginator<*, *> $results
     * @return Pagination
     */
    public static function pagination(Paginator | CursorPaginator $results): array
    {
        if ($results instanceof CursorPaginator) {
            return ['perPage' => $results->perPage(), 'previousCursor' => $results->previousCursor()?->encode(), 'nextCursor' => $results->nextCursor()?->encode()];
        }

        $page = ['page' => $results->currentPage(), 'perPage' => $results->perPage()];

        return $results instanceof LengthAwarePaginator
            ? [...$page, 'total' => $results->total()]
            : [...$page, 'hasMore' => $results->hasMorePages()];
    }

    /** @return Pagination */
    public function customPagination(mixed $results): array
    {
        $mode = match (true) {
            $results instanceof CursorPaginator => PaginationMode::Cursor,
            $results instanceof LengthAwarePaginator => PaginationMode::Default,
            $results instanceof Paginator => PaginationMode::Simple,
            default => null,
        };

        if ($mode !== $this->paginationMode) {
            throw new LogicException('Return a keyed paginator matching the pagination mode.');
        }

        if ($results instanceof CursorPaginator) {
            return ['perPage' => $results->perPage(), 'previousCursor' => $this->protectCursor($results->previousCursor())?->encode(), 'nextCursor' => $this->protectCursor($results->nextCursor())?->encode()];
        }

        return self::pagination($results);
    }

    public function recordFor(Record $record, ?string $column = null): Record
    {
        if (! $this->columnInputs && ! $this->hasDuplicateLinks) {
            return $record;
        }

        $inputs = $column === null ? [] : ($this->columnInputs[$column] ?? []);

        return app(Record::class, [
            'key' => $this->hasDuplicateLinks ? $this->relatedKeys[$record->key] : $record->key,
            'attributes' => array_intersect_key($record->attributes, $this->attributes + $inputs),
        ]);
    }
}

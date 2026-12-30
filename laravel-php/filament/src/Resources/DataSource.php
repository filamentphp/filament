<?php

namespace Filament\Resources;

use Closure;
use Filament\Contracts\HasAttribute;
use Filament\Http\DataController;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Facades\Route;
use LogicException;

class DataSource
{
    use Concerns\EvaluatesResourceCallbacks;
    use Concerns\NarrowsReads;

    /** @var class-string<HasAttribute> | null */
    protected ?string $attributes = null;

    protected ?string $recordTitleAttribute = null;

    protected ?RecordList $list = null;

    protected ?Closure $records = null;

    public function __construct(
        protected ?string $name = null,
    ) {}

    public static function make(?string $name = null): static
    {
        return app(static::class, $name === null ? [] : ['name' => $name]);
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    /** @param class-string<HasAttribute> | null $attributes */
    public function attributes(?string $attributes): static
    {
        $this->attributes = $attributes;

        return $this;
    }

    /** @return list<Attribute> */
    public function getAttributes(): array
    {
        return $this->attributes === null ? [] : Attribute::fromEnum($this->attributes);
    }

    public function recordTitleAttribute(?string $attribute): static
    {
        $this->recordTitleAttribute = $attribute;

        return $this;
    }

    public function getRecordTitleAttribute(): ?string
    {
        return $this->recordTitleAttribute;
    }

    public function list(?RecordList $list): static
    {
        $this->list = $list;

        return $this;
    }

    public function getList(): RecordList
    {
        return $this->list ?? RecordList::make();
    }

    public function records(?Closure $callback): static
    {
        $this->records = $callback;

        return $this;
    }

    public function register(): void
    {
        $name = (string) $this->name;
        $key = 'filament.data-sources.' . $name;

        if (! preg_match('/\A[\w-]+\z/', $name) || app()->bound($key)) {
            throw new LogicException('Standalone data sources need unique names containing only letters, numbers, underscores and hyphens.');
        }

        if ($this->records === null) {
            throw new LogicException("Data source [{$name}] needs `records()`.");
        }

        if (! $this->isEnabled || ($this->lists !== []) || ($this->listModifiers !== [])) {
            throw new LogicException("Data source [{$name}] reads only its own `list()`. Leave it enabled and don't name other lists.");
        }

        app()->instance($key, $this);

        if (! app()->routesAreCached()) {
            Route::middleware('web')
                ->post("_data/{$name}", DataController::class)
                ->defaults('filamentDataSource', $name)
                ->name("filament.data.{$name}");
        }
    }

    /** @internal */
    public function hasStandaloneSettings(): bool
    {
        return ($this->name !== null) || ($this->attributes !== null) || ($this->recordTitleAttribute !== null) || ($this->list !== null) || ($this->records !== null);
    }

    /**
     * @return array<string, mixed>
     *
     * @internal
     */
    public function read(DataRequest $request): array
    {
        if ($request->list !== null) {
            abort(404);
        }

        $offered = [];

        foreach ($this->getAttributes() as $attribute) {
            $offered[$attribute->getName()] = $attribute;
        }

        if ($request->key !== null) {
            abort_unless($this->hasRecord(), 404);
            $only = $this->getRecordOnly();
            $attributes = $request->selectAttributes($only === null ? $offered : array_intersect_key($offered, array_flip($only)));
            $rows = $this->fetch($offered, 1, 1, keys: [$request->key])[0];
            $values = $rows[$request->key] ?? abort(404);

            return ['record' => ['key' => $request->key, 'attributes' => (object) array_intersect_key($values, $attributes)]];
        }

        abort_unless($this->hasDefaultList(), 404);
        $list = $this->applyToList($this->getList(), null);
        $declared = array_fill_keys(array_keys($offered), true);

        if (($sourceOnly = $list->getSourceOnly()) !== null) {
            $offered = array_intersect_key($offered, array_flip($sourceOnly));
        }

        if (($listOnly = $list->getOnly()) !== null) {
            $offered = array_intersect_key($offered, array_flip($listOnly));
        }

        $only = $this->getOnly();
        // Labels only show a title the list offers and the caller may view without a record.
        $title = isset($offered[(string) $this->recordTitleAttribute]) && $offered[$this->recordTitleAttribute]->canViewAttribute() && (($only === null) || in_array($this->recordTitleAttribute, $only, true)) ? $this->recordTitleAttribute : null;

        if ($request->optionLabels !== null) {
            $options = $list->getPaginationPageOptions();

            if (count($request->optionLabels) > max($options)) {
                throw new InvalidSelection('optionLabels');
            }

            [$rows] = $this->fetch($offered, 1, max($options), keys: $request->optionLabels);

            $labels = [];

            foreach ($rows as $key => $values) {
                $labels[(string) $key] = self::label($values, $title, $key);
            }

            return ['optionLabels' => (object) $labels];
        }

        if ($request->hasOptions && ($request->search !== null) && ($title === null)) {
            return ['options' => [], 'hasMore' => false];
        }

        if ($request->hasOptions) {
            $list = (clone $list)->paginationMode(PaginationMode::Simple);
        }

        $selection = $list->select(
            $offered,
            $request->hasOptions ? [] : $request->filters,
            $request->hasOptions ? null : $request->sort,
            $request->direction,
            $request->page,
            $request->hasOptions ? null : $request->perPage,
            $this->getOnly(),
            declared: $declared,
            search: $request->hasOptions ? null : $request->search,
            columnSearches: $request->columnSearches,
            grouping: $request->grouping,
            groupingDirection: $request->groupingDirection,
            forOptions: $request->hasOptions,
        );
        $attributes = $request->selectAttributes($selection->attributes);

        [$rows, $pagination] = $this->fetch($offered, $request->page, $selection->perPage, $selection, $request);

        if ($request->hasOptions) {
            return [
                'options' => array_map(static fn (int | string $key, array $values): array => ['value' => (string) $key, 'label' => self::label($values, $title, $key)], array_keys($rows), $rows),
                'hasMore' => $pagination['hasMore'] ?? (($request->page * $selection->perPage) < $pagination['total']),
            ];
        }

        $records = [];

        foreach ($rows as $key => $values) {
            $group = $selection->describeGroup($key, $values);

            $records[] = [
                'key' => (string) $key,
                'attributes' => (object) array_intersect_key($values, $attributes),
                ...($group === null ? [] : ['group' => $group]),
            ];
        }

        return ['records' => $records, ...$selection->dataGrouping(), ...$pagination];
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * @internal
     */
    public static function label(array $values, ?string $title, int | string | null $key): string
    {
        $label = $title === null ? null : ($values[$title] ?? null);

        return (is_string($label) || is_int($label) || is_float($label)) && ($label !== '') ? (string) $label : (string) $key;
    }

    /**
     * Each row keeps only the offered values the caller may view for it.
     *
     * @param  array<string, Attribute>  $offered
     * @param  list<string> | null  $keys
     * @return array{array<int | string, array<string, mixed>>, array<string, mixed>}
     */
    private function fetch(array $offered, int $page, int $recordsPerPage, ?ListSelection $selection = null, ?DataRequest $request = null, ?array $keys = null): array
    {
        $position = $selection?->resolveCursor(['source', $this->name], $page, $request?->cursor);
        $results = $this->evaluate($this->records ?? throw new LogicException('A standalone data source needs `records()`.'), [
            'filters' => $selection->values ?? [],
            'sortColumn' => $selection?->sort,
            'sortDirection' => $selection->direction ?? 'asc',
            'grouping' => $selection?->grouping?->getId(),
            'groupingDirection' => $selection->groupingDirection ?? 'asc',
            'page' => $position?->encode() ?? $page,
            'paginationMode' => $selection->paginationMode ?? PaginationMode::Simple,
            'recordsPerPage' => $recordsPerPage,
            'search' => $request?->hasOptions ? $request->search : null,
            'listSearch' => $selection?->search?->search,
            'columnSearches' => $selection->search->columnSearches ?? [],
            'searchWords' => $selection->search->searchWords ?? [],
            'columnSearchWords' => $selection->search->columnSearchWords ?? [],
            'searchColumns' => $selection->search->global ?? [],
            'keys' => $keys,
        ]);

        if (! is_iterable($results)) {
            throw new LogicException('Return data source records as attribute arrays indexed by record key.');
        }

        $rows = [];

        foreach ($results as $key => $values) {
            if ((! is_string($key) && ! is_int($key)) || ((string) $key === '') || ! is_array($values)) {
                throw new LogicException('Return data source records as attribute arrays indexed by record key.');
            }

            if (($keys !== null) && ! in_array((string) $key, $keys, true)) {
                continue;
            }

            $row = [];

            foreach ($values as $name => $value) {
                $row[(string) $name] = $value;
            }

            $rows[$key] = array_filter($row, static fn (string $name): bool => isset($offered[$name]) && $offered[$name]->canViewAttribute($row), ARRAY_FILTER_USE_KEY);
        }

        if (($selection !== null) && (! $request?->hasOptions) && ($results instanceof Paginator || $results instanceof CursorPaginator || $selection->paginationMode !== PaginationMode::Default)) {
            return [$rows, $selection->customPagination($results)];
        }

        if ($results instanceof CursorPaginator) {
            throw new LogicException('Return numbered pages or all matching records for options and lookups.');
        }

        if ($results instanceof Paginator) {
            return [$rows, ListSelection::pagination($results)];
        }

        // Without a paginator, the callback returned every matching record.
        return [array_slice($rows, ($page - 1) * $recordsPerPage, $recordsPerPage, preserve_keys: true), ['page' => $page, 'perPage' => $recordsPerPage, 'total' => count($rows)]];
    }
}

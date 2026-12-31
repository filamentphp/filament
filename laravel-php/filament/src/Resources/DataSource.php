<?php

namespace Filament\Resources;

use Closure;
use Filament\Contracts\HasAttribute;
use Filament\Http\DataController;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use LogicException;
use ReflectionFunction;
use ReflectionParameter;

/** @phpstan-import-type Pagination from ListSelection */
class DataSource
{
    use Concerns\EvaluatesResourceCallbacks;
    use Concerns\NarrowsReads;

    /** @var class-string<HasAttribute> | null */
    protected ?string $attributes = null;

    protected ?string $recordTitleAttribute = null;

    protected ?RecordList $list = null;

    protected ?Closure $records = null;

    protected ?Closure $createUsing = null;

    protected ?Closure $updateUsing = null;

    protected ?Closure $deleteUsing = null;

    public function __construct(
        protected ?string $name = null,
    ) {}

    public static function make(?string $name = null): static
    {
        return app(static::class, $name === null ? [] : ['name' => $name]);
    }

    /**
     * Whether each configured read and write callback requests the parameter, so it can scope the service request.
     *
     * @internal
     */
    public function requestsInEveryCallback(string $parameter): bool
    {
        return array_all(
            array_filter([$this->records, $this->createUsing, $this->updateUsing, $this->deleteUsing]),
            static fn (Closure $callback): bool => array_any((new ReflectionFunction($callback))->getParameters(), static fn (ReflectionParameter $candidate): bool => $candidate->getName() === $parameter),
        );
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

    /** @internal */
    public function resolveResourceList(): RecordList
    {
        $list = $this->getList();

        return $this->modifyDefaultListUsing === null ? $list : $list->narrowedBy($this->modifyDefaultListUsing, forProvider: true);
    }

    public function records(?Closure $callback): static
    {
        $this->records = $callback;

        return $this;
    }

    public function hasRecord(): bool
    {
        return $this->hasRecord && ($this->name === null || $this->records !== null);
    }

    public function hasDefaultList(): bool
    {
        return $this->hasDefaultList && ($this->name === null || $this->records !== null);
    }

    public function createUsing(?Closure $callback): static
    {
        $this->createUsing = $callback;

        return $this;
    }

    public function updateUsing(?Closure $callback): static
    {
        $this->updateUsing = $callback;

        return $this;
    }

    public function deleteUsing(?Closure $callback): static
    {
        $this->deleteUsing = $callback;

        return $this;
    }

    /** @internal */
    public function supportsWrite(string $operation): bool
    {
        return match ($operation) {
            'create' => $this->createUsing !== null,
            'update' => $this->hasRecord() && $this->updateUsing !== null,
            'delete' => $this->hasRecord() && $this->deleteUsing !== null,
            default => false,
        };
    }

    /** @internal */
    public function requireWrite(string $operation): void
    {
        if ($operation !== 'create' && ! $this->hasRecord()) {
            throw new LogicException("The [{$operation}] operation requires record lookups on data source [{$this->name}].");
        }

        if (! $this->supportsWrite($operation)) {
            throw new LogicException("The [{$operation}] operation requires `{$operation}Using()` on data source [{$this->name}].");
        }
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?Model $tenant = null, ?Model $parentRecord = null): Record
    {
        $record = $this->evaluate($this->createUsing ?? throw new LogicException('This source does not support creation.'), ['data' => $data, 'tenant' => $tenant, 'parentRecord' => $parentRecord]);

        if (! $record instanceof Record || (string) $record->key === '') {
            throw new LogicException('Return the created record with its key.');
        }

        return $record;
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Record $record, array $data, ?Model $tenant = null, ?Model $parentRecord = null): Record
    {
        $saved = $this->evaluate($this->updateUsing ?? throw new LogicException('This source does not support updates.'), ['record' => $record, 'data' => $data, 'tenant' => $tenant, 'parentRecord' => $parentRecord]);

        if (! $saved instanceof Record || (string) $saved->key !== (string) $record->key) {
            throw new LogicException('Return the updated record with its original key.');
        }

        return $saved;
    }

    /** @internal */
    public function delete(Record $record, ?Model $tenant = null, ?Model $parentRecord = null): void
    {
        $this->evaluate($this->deleteUsing ?? throw new LogicException('This source does not support deletion.'), ['record' => $record, 'tenant' => $tenant, 'parentRecord' => $parentRecord]);
    }

    /** @internal */
    public function find(int | string $key, ?Model $tenant = null, ?Model $parentRecord = null): ?Record
    {
        if (! $this->hasRecord()) {
            throw new LogicException('This source does not support record lookups.');
        }

        [$rows] = $this->load(new DataRequest(key: (string) $key), 1, tenant: $tenant, parentRecord: $parentRecord);

        return isset($rows[$key]) ? app(Record::class, ['key' => $key, 'attributes' => $rows[$key]]) : null;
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
        return ($this->name !== null) || ($this->attributes !== null) || ($this->recordTitleAttribute !== null) || ($this->list !== null) || ($this->records !== null)
            || ($this->createUsing !== null) || ($this->updateUsing !== null) || ($this->deleteUsing !== null);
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
            [$rows] = $this->load($request, 1, offered: $offered);
            $values = $rows[$request->key] ?? abort(404);

            return ['record' => ['key' => $request->key, 'attributes' => (object) array_intersect_key($values, $attributes)]];
        }

        abort_unless($this->hasDefaultList(), 404);
        $list = $this->applyToList($this->getList(), null);
        $declared = array_fill_keys(array_keys($offered), true);

        return $this->readList($request, $list, $offered, $declared, $this->getOnly(), $this->recordTitleAttribute);
    }

    /**
     * @internal
     *
     * @param  array<string, Attribute>  $offered
     * @param  array<string, true>  $declared
     * @param  list<string> | null  $only
     * @param  (Closure(Record): bool) | null  $canView
     * @return array<string, mixed>
     */
    public function readList(DataRequest $request, RecordList $list, array $offered, array $declared, ?array $only, ?string $title, ?Model $tenant = null, ?Closure $canView = null, ?string $slug = null, ?Model $parentRecord = null): array
    {
        if ($list->getSummarizers() !== []) {
            throw new LogicException('A data source does not support summaries.');
        }

        if (($sourceOnly = $list->getSourceOnly()) !== null) {
            $offered = array_intersect_key($offered, array_flip($sourceOnly));
        }

        if (($listOnly = $list->getOnly()) !== null) {
            $offered = array_intersect_key($offered, array_flip($listOnly));
        }

        // Labels only show a title the list offers and the caller may view without a record.
        $title = isset($offered[(string) $title]) && $offered[$title]->canViewAttribute() && (($only === null) || in_array($title, $only, true)) ? $title : null;

        if ($request->optionLabels !== null) {
            $options = $list->getPaginationPageOptions();

            if (count($request->optionLabels) > max($options)) {
                throw new InvalidSelection('optionLabels');
            }

            [$rows] = $this->load($request, max($options), tenant: $tenant, canView: $canView, offered: $offered, parentRecord: $parentRecord);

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
            $only,
            declared: $declared,
            search: $request->hasOptions ? null : $request->search,
            columnSearches: $request->columnSearches,
            grouping: $request->grouping,
            groupingDirection: $request->groupingDirection,
            forOptions: $request->hasOptions,
        );
        $attributes = $request->selectAttributes($selection->attributes);

        $scope = $slug === null ? [] : ['data', $slug, $request->list];
        [$rows, $pagination] = $this->load($request, $selection->perPage, $selection, $tenant, $scope, $canView, $offered, $parentRecord);

        if ($request->hasOptions) {
            return [
                'options' => array_map(static fn (int | string $key, array $values): array => ['value' => (string) $key, 'label' => self::label($values, $title, $key)], array_keys($rows), $rows),
                'hasMore' => $pagination['hasMore'] ?? (isset($pagination['total']) && ($request->page * $selection->perPage) < $pagination['total']),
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
     * @internal
     *
     * @param  array<array-key, mixed>  $scope
     * @param  (Closure(Record): bool) | null  $canView
     * @param  array<string, Attribute> | null  $offered
     * @return array{array<int | string, array<string, mixed>>, Pagination}
     */
    public function load(DataRequest $request, int $recordsPerPage, ?ListSelection $selection = null, ?Model $tenant = null, array $scope = [], ?Closure $canView = null, ?array $offered = null, ?Model $parentRecord = null): array
    {
        $keys = $request->key === null ? $request->optionLabels : [$request->key];
        $page = $request->page;
        $position = $selection?->resolveCursor(['source', $this->name, ...$scope], $page, $request->cursor);
        $results = $this->evaluate($this->records ?? throw new LogicException('A standalone data source needs `records()`.'), [
            'tenant' => $tenant,
            'parentRecord' => $parentRecord,
            'list' => $request->list,
            'filters' => $selection?->describedValues() ?? [],
            'sortColumn' => $selection?->sort,
            'sortDirection' => $selection->direction ?? 'asc',
            'grouping' => $selection?->grouping?->getId(),
            'groupingDirection' => $selection->groupingDirection ?? 'asc',
            'page' => $position?->encode() ?? $page,
            'paginationMode' => $selection->paginationMode ?? PaginationMode::Simple,
            'recordsPerPage' => $recordsPerPage,
            'search' => $request->hasOptions ? $request->search : null,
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

            if ($canView && ! $canView(app(Record::class, ['key' => $key, 'attributes' => $row]))) {
                if ($results instanceof Paginator || $results instanceof CursorPaginator) {
                    throw new LogicException('Restrict records to the caller before paginating a data source.');
                }

                continue;
            }

            $rows[$key] = $offered === null ? $row : array_filter($row, static fn (string $name): bool => isset($offered[$name]) && $offered[$name]->canViewAttribute($row), ARRAY_FILTER_USE_KEY);
        }

        if (($selection !== null) && (! $request->hasOptions) && ($results instanceof Paginator || $results instanceof CursorPaginator || $selection->paginationMode !== PaginationMode::Default)) {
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

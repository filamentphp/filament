<?php

namespace Filament\Tables;

use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\Concerns\ReadsModels;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Method;
use Filament\Schemas\Slot;
use Filament\Tables\Columns\Column;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use LogicException;

class Table extends Component
{
    use ReadsModels;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected ?string $resource = null;

    protected ?string $list = null;

    /** @var Builder<covariant Model> | Closure | null */
    protected Builder | Closure | null $query = null;

    protected ?Closure $records = null;

    /** @var array<string, Column> | null */
    protected ?array $tableColumns = null;

    protected ?RecordList $defaults = null;

    protected bool $isPaginated = false;

    protected Component | Closure | null $emptyState = null;

    protected string | Closure | null $emptyStateHeading = null;

    protected string | Closure | null $recordUrl = null;

    protected bool $hasCustomRecordUrl = false;

    public static function make(): static
    {
        return app(static::class);
    }

    public function __clone(): void
    {
        if ($this->emptyState instanceof Component) {
            $this->emptyState = $this->emptyState->copyForConfiguration();
        }

        if ($this->tableColumns !== null) {
            $this->tableColumns = array_map(static fn (Column $column): Column => clone $column, $this->tableColumns);
        }

        if ($this->defaults !== null) {
            $this->defaults = clone $this->defaults;
        }
    }

    public function getType(): string
    {
        return 'table';
    }

    public function getKey(): string
    {
        return parent::getKey() ?? $this->resource ?? 'table';
    }

    public function allowsRealtime(): bool
    {
        return false;
    }

    public function resource(string $slug): static
    {
        $this->resource = $slug;

        return $this;
    }

    public function list(?string $name): static
    {
        $this->list = $name;

        return $this;
    }

    /** @param Builder<covariant Model> | Closure | null $query */
    public function query(Builder | Closure | null $query): static
    {
        $this->query = $query;

        return $this;
    }

    public function records(?Closure $callback): static
    {
        $this->records = $callback;

        return $this;
    }

    /** @param list<Column> | array<string, int> | int $columns */
    public function columns(array | int $columns = 2): static
    {
        if (! is_array($columns)) {
            throw new LogicException('Expected a list of table columns.');
        }

        $this->tableColumns = [];

        foreach ($columns as $column) {
            if ((! $column instanceof Column) || (trim($column->getName()) === '') || isset($this->tableColumns[$column->getName()])) {
                throw new LogicException('Table columns need unique, non-empty names.');
            }

            $this->tableColumns[$column->getName()] = $column;
        }

        return $this;
    }

    /** @return array<string, Column> | null */
    public function getColumns(): ?array
    {
        return $this->tableColumns;
    }

    /** @param list<Filter> | Closure $filters */
    public function filters(array | Closure $filters): static
    {
        ($this->defaults ??= RecordList::make())->filters($filters);

        return $this;
    }

    public function defaultSort(string | Closure | null $column, string | Closure | null $direction = 'asc'): static
    {
        ($this->defaults ??= RecordList::make())->defaultSort($column, $direction);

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
        $this->isPaginated = $options !== null;
        ($this->defaults ??= RecordList::make())->paginationPageOptions($options);

        return $this;
    }

    public function defaultPaginationPageOption(int | Closure | null $option): static
    {
        ($this->defaults ??= RecordList::make())->defaultPaginationPageOption($option);

        return $this;
    }

    public function emptyState(Component | Closure | null $emptyState): static
    {
        $this->emptyState = $emptyState;

        return $this;
    }

    public function getSlots(): array
    {
        $slot = app(Slot::class, ['name' => 'emptyState', 'owner' => $this, 'allowsFields' => false]);

        return [$slot->schema($this->emptyState instanceof Component
            ? [$this->emptyState]
            : fn (Context $context): array => [$this->getEmptyState($context->forComponent($this))])];
    }

    public function getEmptyState(Context $context): Component
    {
        $defaults = $this->resource === null ? null : Panel::fromRequest($context->request)->getResource($this->resource)->getTableForMount($this);
        $emptyState = $this->emptyState ?? $defaults?->emptyState;

        if ($emptyState instanceof Component) {
            return $emptyState;
        }

        $heading = $this->emptyStateHeading ?? $defaults?->emptyStateHeading;
        $default = EmptyState::make($heading instanceof Closure
            ? fn (Context $context) => $this->evaluate($heading, $context->forComponent($this)) ?? 'No records'
            : ($heading ?? 'No records'))
            ->icon('tables::empty-state')
            ->iconColor(Color::Gray)
            ->contained(false);

        $component = $this->evaluate($emptyState, $context, ['emptyState' => $default]) ?? $default;

        if (! $component instanceof Component) {
            throw new LogicException('The table empty state callback must return a schema component or null.');
        }

        return $component;
    }

    public function emptyStateHeading(string | Closure | null $heading): static
    {
        $this->emptyStateHeading = $heading;

        return $this;
    }

    public function recordUrl(string | Closure | null $url): static
    {
        $this->recordUrl = $url;
        $this->hasCustomRecordUrl = true;

        return $this;
    }

    /**
     * @return array<string, Attribute>
     *
     * @internal
     */
    public function getBoundAttributes(): array
    {
        return array_filter(array_map(static fn (Column $column): ?Attribute => $column->getAttribute(), $this->getColumns() ?? []));
    }

    /** @internal */
    public function getListDefaults(): RecordList
    {
        if (($this->resource !== null) || ($this->query !== null) || ($this->records !== null) || ($this->list !== null)) {
            throw new LogicException('A resource owns its table data source.');
        }

        $defaults = $this->defaults === null ? RecordList::make() : clone $this->defaults;

        return $this->getColumns() === null ? $defaults : $defaults->only(array_keys($this->getBoundAttributes()));
    }

    public function validate(): void
    {
        if ($this->resource !== null) {
            if (($this->query !== null) || ($this->records !== null) || ($this->defaults !== null)) {
                throw new LogicException('Configure records and list settings on the resource.');
            }
        } elseif ((($this->query === null) === ($this->records === null)) || ($this->list !== null) || ! $this->getColumns()) {
            throw new LogicException('A standalone table needs columns and either a query or custom records.');
        }
    }

    public function getMethods(): array
    {
        return [...parent::getMethods(),
            'getRecords' => Method::make(function (Context $context, array $arguments): array {
                $result = $this->read($context, $arguments);

                if ($result['records'] === []) {
                    $result['emptyState'] = $context->renderChildren();
                }

                return $result;
            }),
            'openRecord' => Method::make(fn (Context $context, array $arguments): string => $this->read($context, $arguments, true)),
        ];
    }

    public function getProps(Context $context): array
    {
        return $this->read($context, []);
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return ($opening is true ? string : array<string, mixed>)
     */
    private function read(Context $context, array $arguments, bool $opening = false): array | string
    {
        $input = $arguments['filters'] ?? [];
        $sort = $arguments['sort'] ?? null;
        $direction = $arguments['direction'] ?? 'asc';
        $page = $arguments['page'] ?? 1;
        $perPage = $arguments['perPage'] ?? null;
        $key = $arguments['key'] ?? null;

        if (! is_array($input) || (($sort !== null) && ! is_string($sort)) || ! is_string($direction) || ! is_int($page) || (($perPage !== null) && ! is_int($perPage))) {
            throw ValidationException::withMessages(['arguments' => 'The table selection is invalid.']);
        }

        $filters = [];

        foreach ($input as $name => $value) {
            if (! is_string($name)) {
                throw ValidationException::withMessages(['arguments.filters' => 'The table filters are invalid.']);
            }

            if (($value !== null) && ($value !== '')) {
                $filters[$name] = $value;
            }
        }

        $resource = $this->resource === null ? null : Panel::fromRequest($context->request)->getResource($this->resource);
        $defaults = null;

        try {
            if ($resource !== null) {
                [$results, $selection, $defaults] = $resource->readList($this->list, $filters, $sort, $direction, $page, $perPage, mount: $this);
                $rows = $results->items();
                $total = $results->total();
            } else {
                [$rows, $total, $selection] = $this->loadRecords($context, $filters, $sort, $direction, $page, $perPage);
            }
        } catch (InvalidSelection $exception) {
            throw ValidationException::withMessages(['arguments.' . $exception->field => $exception->getMessage()]);
        }

        $records = [];

        foreach ($rows as $row) {
            if (((string) $row->key === '') || isset($records[$row->key])) {
                throw new LogicException('Table records need unique, non-empty keys.');
            }
            $records[$row->key] = $row;
        }

        $url = $this->hasCustomRecordUrl ? $this->recordUrl : $defaults?->recordUrl;

        if ($opening) {
            if (! is_string($key) || ! isset($records[$key]) || ($url === null)) {
                abort(404);
            }

            $record = $records[$key];

            if (($resource !== null) && ($resource->find($record->key, only: [])?->key !== $record->key)) {
                abort(404);
            }

            $destination = $context->evaluate($url, $this, ['record' => $record]);

            if (! is_string($destination) || ($destination === '')) {
                abort(404);
            }

            return $destination;
        }

        $columns = $this->getColumns() ?? $defaults?->getColumns();

        if (! $columns) {
            throw new LogicException('A table needs columns.');
        }

        $columns = array_values(array_filter($columns, static fn (Column $column): bool => ($column->getAttribute() === null) || isset($selection->attributes[$column->getName()])));

        return [
            'columns' => array_map(static fn (Column $column): array => [
                'name' => $column->getName(), 'label' => $column->getLabel($context), 'sortable' => in_array($column->getName(), $selection->sorts, true),
            ], $columns),
            'records' => array_map(static fn (Record $record): array => [
                'key' => (string) $record->key,
                'cells' => array_map(static fn (Column $column): array => $column->render($context, $record), $columns),
            ], array_values($records)),
            'filters' => $this->renderFilters($context, $selection),
            'sort' => $sort, 'direction' => $direction, 'page' => $page, 'perPage' => $selection->perPage,
            'paginationPageOptions' => (($this->records !== null) && ! $this->isPaginated) ? [] : $selection->pageOptions,
            'total' => $total,
            'hasRecordUrl' => $url !== null,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{list<Record>, int, ListSelection}
     */
    private function loadRecords(Context $context, array $filters, ?string $sort, string $direction, int $page, ?int $perPage): array
    {
        $list = $this->defaults === null ? RecordList::make() : clone $this->defaults;

        if ($this->query !== null) {
            $source = $context->evaluate($this->query, $this);

            if (! $source instanceof Builder) {
                throw new LogicException('A table query must return an Eloquent builder.');
            }

            $query = $this->modelQuery(clone $source);
            $attributes = $this->visibleAttributes($query->getModel(), $this->getBoundAttributes());
            $selection = $list->select($attributes, $filters, $sort, $direction, $page, $perPage, columns: $this->getColumns());
            $results = $this->paginateQuery($query, $selection, $page, validateInput: true);

            return [array_values($results->items()), $results->total(), $selection];
        }

        if (! $this->isPaginated) {
            if ($page !== 1) {
                throw new InvalidSelection('page');
            }
            $list->paginated([10]);
        }

        $selection = $list->select($this->getBoundAttributes(), $filters, $sort, $direction, $page, $perPage, columns: $this->getColumns());
        $results = $context->evaluate($this->records, $this, [
            'filters' => $selection->values,
            'sort' => [$selection->sort, $selection->direction],
            'sortColumn' => $selection->sort,
            'sortDirection' => $selection->direction,
            'page' => $page,
            'recordsPerPage' => $selection->perPage,
        ]);

        if ($this->isPaginated !== ($results instanceof LengthAwarePaginator) || ! is_iterable($results)) {
            throw new LogicException('Return a keyed paginator for a paginated table or keyed records otherwise.');
        }

        $rows = [];

        foreach ($results as $key => $attributes) {
            if ((! is_string($key) && ! is_int($key)) || ! is_array($attributes)) {
                throw new LogicException('Table records must be attribute arrays indexed by record key.');
            }

            $values = [];

            foreach ($attributes as $name => $value) {
                if (! is_string($name)) {
                    throw new LogicException('A table record needs named attributes.');
                }
                $values[$name] = $value;
            }

            $rows[] = app(Record::class, ['key' => $key, 'attributes' => $values]);
        }

        return [$rows, $results instanceof LengthAwarePaginator ? $results->total() : count($rows), $selection];
    }

    /** @return list<array<string, mixed>> */
    private function renderFilters(Context $context, ListSelection $selection): array
    {
        if ($selection->filters === []) {
            return [];
        }

        $fields = [];

        foreach ($selection->filters as $filter) {
            $fields[] = $filter instanceof SelectFilter
                ? Select::make($filter->getName())->placeholder('All')->options($filter->getOptions())
                : TextInput::make($filter->getName());
        }

        return Form::make('filters')->submitAction(false)->schema($fields)->render($context->forSurface(), 'filters')['schema'];
    }
}

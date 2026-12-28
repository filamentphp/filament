<?php

namespace Filament\Tables;

use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Inspection;
use Filament\Localization;
use Filament\Panel;
use Filament\Persistence\AfterSaveException;
use Filament\Resources\Attribute;
use Filament\Resources\Concerns\ReadsModels;
use Filament\Resources\Filters\BaseFilter;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\QueryFilter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Resources\Pages\ListTab;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Method;
use Filament\Schemas\Slot;
use Filament\Subject\SubjectScope;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\EditableColumn;
use Filament\Tables\Concerns\HasBulkActions;
use Filament\Tables\Concerns\HasRecordActions;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

class Table extends Component
{
    use HasBulkActions;
    use HasRecordActions;
    use ReadsModels;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var Builder<covariant Model> | Closure | null */
    protected Builder | Closure | null $query = null;

    protected ?Closure $records = null;

    /** @var array<string, Column> | null */
    protected ?array $tableColumns = null;

    protected ?RecordList $defaults = null;

    private ?string $listName = null;

    /** @var array<string | int, ListTab> */
    private array $tabs = [];

    private ?string $defaultActiveTab = null;

    private ?string $resourceSlug = null;

    private ?string $pluralModelLabel = null;

    protected bool $isPaginated = false;

    protected bool | Closure $isEmbeddable = true;

    protected Component | Closure | null $emptyState = null;

    protected string | Closure | null $emptyStateHeading = null;

    protected string | Closure | null $recordUrl = null;

    public static function make(): static
    {
        return app(static::class);
    }

    public function __clone(): void
    {
        parent::__clone();

        $this->toolbarActions = array_map(static fn ($action) => $action->copyForConfiguration(), $this->toolbarActions);
        $this->recordActions = array_map(static fn ($action) => $action->copyForConfiguration(), $this->recordActions);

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
        return parent::getKey() ?? 'table';
    }

    public function embeddable(bool | Closure $condition = true): static
    {
        $this->isEmbeddable = $condition;

        return $this;
    }

    /**
     * Describes the `embeddable()` setting, or returns `null` when embedding is off.
     *
     * @return array<string, mixed> | null
     *
     * @internal
     */
    public function inspectEmbeddable(Inspection $inspection): ?array
    {
        return match ($this->isEmbeddable) {
            true => Inspection::none(),
            false => null,
            default => $inspection->dynamic('embeddable() callback'),
        };
    }

    public function isEmbeddable(Context $context): bool
    {
        return (bool) $context->evaluate($this->isEmbeddable, $this);
    }

    /** @internal */
    public function listDefaults(RecordList $list, string $resourceSlug, ?string $name = null, ?string $pluralModelLabel = null): static
    {
        $this->key ??= ($name === null) ? $resourceSlug : "{$resourceSlug}:{$name}";
        $this->defaults = RecordList::make()->withDefaults($list);
        $this->resourceSlug = $resourceSlug;
        $this->listName = $name;
        $this->pluralModelLabel = $pluralModelLabel;

        return $this;
    }

    /** @internal */
    public function getResourceSlug(): ?string
    {
        return $this->resourceSlug;
    }

    /**
     * @internal
     *
     * @return array<string | int, string | null>
     */
    public function getListNames(): array
    {
        return $this->tabs === [] ? [$this->listName] : array_map(static fn (ListTab $tab): ?string => $tab->getList(), $this->tabs);
    }

    /**
     * @internal
     *
     * @param  non-empty-array<string | int, ListTab>  $tabs
     */
    public function listTabs(array $tabs, string $default): static
    {
        $this->tabs = $tabs;
        $this->defaultActiveTab = $default;
        // Only keep page overrides here. The selected list supplies the defaults at read time.
        $this->defaults = null;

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

    /** @param list<BaseFilter> | Closure $filters */
    public function filters(array | Closure $filters): static
    {
        ($this->defaults ??= RecordList::make())->filters($filters);

        return $this;
    }

    public function sort(string $name, ?Closure $query = null): static
    {
        ($this->defaults ??= RecordList::make())->sort($name, $query);

        return $this;
    }

    public function defaultSort(string | Closure | null $column, string | Closure | null $direction = 'asc'): static
    {
        ($this->defaults ??= RecordList::make())->defaultSort($column, $direction);

        return $this;
    }

    public function paginationMode(PaginationMode | Closure | null $mode): static
    {
        ($this->defaults ??= RecordList::make())->paginationMode($mode);

        return $this;
    }

    public function getPaginationMode(): PaginationMode
    {
        return $this->defaults?->getPaginationMode() ?? PaginationMode::Default;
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

        // Only a custom empty state callback can add components that inspection can't see.
        $slots = [$slot->schema(match (true) {
            $this->emptyState instanceof Component => [$this->emptyState],
            $this->emptyState === null => [$this->getDefaultEmptyState()],
            default => fn (Context $context): array => [$this->getEmptyState($context->forComponent($this))],
        })];

        if ($this->toolbarActions !== []) {
            $slots[] = app(Slot::class, ['name' => 'toolbarActions', 'owner' => $this, 'allowsFields' => false])->schema($this->toolbarActions);
        }

        return $slots;
    }

    public function getEmptyState(Context $context): Component
    {
        $emptyState = $this->emptyState;

        if ($emptyState instanceof Component) {
            return $emptyState;
        }

        $default = $this->getDefaultEmptyState();
        $component = $this->evaluate($emptyState, $context, ['emptyState' => $default]) ?? $default;

        if (! $component instanceof Component) {
            throw new LogicException('The table empty state callback must return a schema component or null.');
        }

        return $component;
    }

    private function getDefaultEmptyState(): EmptyState
    {
        $heading = $this->emptyStateHeading;

        return EmptyState::make(is_string($heading) ? $heading : fn (Context $context) => $this->evaluate($heading, $context->forComponent($this))
            ?? Localization::get('filament-tables::table.empty.heading', ['model' => $this->pluralModelLabel ?? Localization::get('filament-tables::table.default_plural_model_label')]))
            ->icon('tables::empty-state')
            ->iconColor(Color::Gray)
            ->contained(false);
    }

    public function emptyStateHeading(string | Closure | null $heading): static
    {
        $this->emptyStateHeading = $heading;

        return $this;
    }

    public function recordUrl(string | Closure | null $url): static
    {
        $this->recordUrl = $url;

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
        if (($this->query !== null) || ($this->records !== null)) {
            throw new LogicException('A resource owns its table data source.');
        }

        $defaults = $this->defaults === null ? RecordList::make() : clone $this->defaults;

        return $this->getColumns() === null ? $defaults : $defaults->only(array_keys($this->getBoundAttributes()));
    }

    public function validate(): void
    {
        if ((($this->query === null) === ($this->records === null)) || ! $this->getColumns()) {
            throw new LogicException('A table needs columns and either a query or custom records.');
        }

        if ($this->toolbarActions && $this->resourceSlug === null) {
            throw new LogicException('Bulk actions require a resource table.');
        }
    }

    public function getMethods(): array
    {
        return [...parent::getMethods(),
            ...$this->tabs === [] ? [] : ['getTabBadges' => Method::make($this->getTabBadges(...))],
            ...$this->hasEditableColumns() ? ['updateTableColumnState' => Method::isolated($this->updateTableColumnState(...))] : [],
            'getRecords' => Method::make(function (Context $context, array $arguments): array {
                $result = $this->read($context, $arguments);

                if ($result['records'] === []) {
                    $result['emptyState'] = array_slice($context->renderChildren(), 0, 1);
                }

                return $result;
            }),
            'openRecord' => Method::make(function (Context $context, array $arguments): string {
                [$records, , $selection] = $this->selectedRecords($context, $arguments, true);
                $key = $arguments['key'] ?? null;

                if (! is_string($key) || ! isset($records[$key]) || $this->recordUrl === null) {
                    abort(404);
                }

                $destination = $context->evaluate($this->recordUrl, $this, ['record' => $selection->recordFor($records[$key])]);

                return is_string($destination) && $destination !== '' ? $destination : abort(404);
            }),
        ];
    }

    public function getProps(Context $context): array
    {
        return $this->read($context, []);
    }

    private function getTabBadges(Context $context): object
    {
        $resource = $context->evaluate($this->query, $this);

        if (! $resource instanceof Resource) {
            throw new LogicException('List tabs require a resource table.');
        }

        $resource->authorizeViewAny();
        $badges = [];

        foreach ($this->tabs as $key => $tab) {
            if ($tab->hasBadge($context)) {
                [, $list] = $resource->resolveTableList($tab->getList());
                $badges[$key] = (string) $resource->scopedQuery($list, modifyQueryUsing: $tab->getModifyQueryUsing())->count();
            }
        }

        return (object) $badges;
    }

    /** @param array<array-key, mixed> $table */
    private function tableActionContext(Context $context, array $table): Context
    {
        // Query builder rules need the table's original JSON shapes, not the action's arguments.
        $context = $context->withArguments(array_filter($table, is_string(...), ARRAY_FILTER_USE_KEY));
        $context->wireRequest = (object) ['arguments' => $context->wireRequest->table ?? null];

        return $context;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array{array<array-key, Record>, array<string, mixed>, ListSelection, array<array-key, SubjectScope>, ?\Filament\Resources\Resource, ?Builder<Model>, ?string, array<array-key, SubjectScope>}
     */
    private function selectedRecords(Context $context, array $arguments, bool $opening = false, bool $withSubjects = false, bool $keyed = false): array
    {
        $activeTab = null;

        if ($this->tabs !== []) {
            $activeTab = ($arguments + $context->request->query->all() + ['tab' => $this->defaultActiveTab])['tab'];

            if (! is_string($activeTab) || ! isset($this->tabs[$activeTab])) {
                abort(404);
            }
        }

        $input = $arguments['filters'] ?? [];
        $sort = $arguments['sort'] ?? null;
        $direction = $arguments['direction'] ?? 'asc';
        $page = $arguments['page'] ?? 1;
        $cursor = $arguments['cursor'] ?? null;
        $perPage = $arguments['perPage'] ?? null;

        if (! is_array($input) || (($sort !== null) && ! is_string($sort)) || ! is_string($direction) || ! is_int($page) || (($perPage !== null) && ! is_int($perPage)) || (($cursor !== null) && ! is_string($cursor))) {
            throw ValidationException::withMessages(['arguments' => Localization::get('filament-tables::validation.invalid_selection')]);
        }

        $filters = [];

        foreach ($input as $name => $value) {
            if (! is_string($name)) {
                throw ValidationException::withMessages(['arguments.filters' => Localization::get('filament-tables::validation.invalid_filters')]);
            }

            if (($value !== null) && ($value !== '')) {
                $filters[$name] = $value;
            }
        }

        try {
            $useDefaults = ! array_key_exists('filters', $arguments);
            [$rows, $pagination, $selection, $models, $resource, $query] = $this->loadRecords($context, $filters, $sort, $direction, $page, $perPage, $opening, $useDefaults, $cursor, $activeTab, $withSubjects);

            if (! $opening && ! $keyed && ($rows === []) && (($page > 1) || ($cursor !== null))) {
                $lastPage = is_int($pagination['total'] ?? null) ? max(1, (int) ceil($pagination['total'] / $selection->perPage)) : 1;

                if (($cursor !== null) || ($page > $lastPage)) {
                    $cursor = null;
                    [$rows, $pagination, $selection, $models, $resource, $query] = $this->loadRecords($context, $filters, $sort, $direction, $lastPage, $perPage, $opening, $useDefaults, null, $activeTab, $withSubjects);
                }
            }
        } catch (InvalidSelection $exception) {
            throw ValidationException::withMessages(['arguments.' . $exception->field => $exception->getMessage()]);
        }

        $records = [];
        $subjects = [];
        $readOnly = [];

        foreach ($rows as $row) {
            if (((string) $row->key === '') || isset($records[$row->key])) {
                throw new LogicException('Table records need unique, non-empty keys.');
            }
            $records[$row->key] = $row;

            if ($withSubjects && ((! $opening && ! $keyed) || ((string) $row->key === ($arguments['key'] ?? null)))) {
                $record = $this->query === null ? $row : $models[$row->key];

                if ($resource === null || ($record instanceof Model && $resource->canView($record))) {
                    $subjects[$row->key] = new SubjectScope($record::class, $record, $context->getSubjectScope(), $resource);

                    if (! $opening && $record instanceof Model && Resource::isRecordTrashed($record)) {
                        $readOnly[$row->key] = $subjects[$row->key];
                    }
                }
            }
        }

        // A resource can share reads while the panel still limits form writes to the tenant's models.
        if ($subjects && ! $opening && $resource && $this->hasEditableColumns() && $context->getTenantIdentity() !== null) {
            $panel = Panel::fromRequest($context->request);
            $model = $resource->getModel();

            if ((! $resource->isScopedToTenant() || $resource->getTenantOwnershipRelationshipName() !== $panel->getTenantOwnershipRelationshipName($model))
                && $panel->getTenantOwnershipForModel($model, $context->request) !== null) {
                $owned = $context->newQuery($model)->whereKey(array_keys($subjects))->toBase()->pluck(app($model)->getKeyName());
                $readOnly += array_diff_key($subjects, $owned->flip()->all());
            }
        }

        return [$records, [...$pagination, ...($cursor !== null ? ['cursor' => $cursor] : [])], $selection, $subjects, $resource, $query, $activeTab, $readOnly];
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $table
     */
    public function resolveRecord(Context $context, array $table): Model | Record | null
    {
        abort_if(array_key_exists('selection', $table), 404);
        $key = $table['key'] ?? null;

        if (! is_string($key)) {
            return null;
        }

        [, , , $subjects] = $this->selectedRecords($this->tableActionContext($context, $table), $table, opening: true, withSubjects: true);

        $record = $subjects[$key]->instance ?? null;

        return $record instanceof Model || $record instanceof Record ? $record : null;
    }

    private function hasEditableColumns(): bool
    {
        return array_any($this->getColumns() ?? [], static fn (Column $column): bool => $column instanceof EditableColumn);
    }

    /** @return list<Column> */
    private function visibleColumns(ListSelection $selection): array
    {
        $columns = $this->getColumns();

        if (! $columns) {
            throw new LogicException('A table needs columns.');
        }

        return array_values(array_filter($columns, fn (Column $column): bool => $this->isColumnVisible($column, $selection)));
    }

    private function isColumnVisible(Column $column, ListSelection $selection): bool
    {
        if ($column->getAttribute() !== null) {
            return isset($selection->attributes[$column->getName()]);
        }

        return ! $column instanceof EditableColumn || $column->canViewAttribute();
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array{columns?: list<string>, record: array<string, mixed> | null}
     */
    private function updateTableColumnState(Context $context, array $arguments): array
    {
        $key = $arguments['key'] ?? null;
        $name = $arguments['column'] ?? null;

        if (! is_string($key) || ! is_string($name) || ! array_key_exists('input', $arguments) || array_key_exists('selection', $arguments)) {
            abort(404);
        }

        $column = $this->getColumns()[$name] ?? null;

        if (! $column instanceof EditableColumn) {
            abort(404);
        }

        [$records, , $selection, $subjects, , , , $readOnly] = $this->selectedRecords($context, $arguments, withSubjects: true, keyed: true);
        $subject = $subjects[$key] ?? abort(404);
        $here = $context->withSubjectScope($subject);
        abort_unless($this->isColumnVisible($column, $selection), 404);
        $display = $selection->recordFor($records[$key], $name);
        abort_if(isset($readOnly[$key]) || ! $column->canRead($here, $display), 404);

        if ($subject->instance instanceof Model) {
            $subject->resource?->authorizeEdit($subject->instance);
        }
        $column->updateState($here, $subject->resource, $display, $arguments['input']);

        try {
            [$records, $pagination, $selection, $subjects, $resource, $query, $activeTab, $readOnly] = $this->selectedRecords($context, $arguments, withSubjects: true, keyed: true);

            if (! isset($subjects[$key])) {
                return ['record' => null];
            }

            $columns = $this->visibleColumns($selection);
            $actions = $this->getRecordActions();
            [, $checkboxes] = $this->toolbarActions === [] ? [[], []] : $this->selectionControls($context, [], [$key => $records[$key]], $pagination, $selection, $resource, $query, $activeTab);

            return [
                'columns' => array_map(static fn (Column $column): string => $column->getName(), $columns),
                'record' => [
                    ...$this->renderRecord($context, $records[$key], $selection, $columns, $subjects[$key], $actions === [] ? null : Schema::from($actions), isset($readOnly[$key])),
                    ...($checkboxes[$key] ?? []),
                ],
            ];
        } catch (Throwable $exception) {
            throw new AfterSaveException('The table row could not be refreshed after saving.', previous: $exception);
        }
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function read(Context $context, array $arguments): array
    {
        $actions = $this->getRecordActions();
        $schema = $actions === [] ? null : Schema::from($actions);
        [$records, $pagination, $selection, $subjects, $resource, $query, $activeTab, $readOnly] = $this->selectedRecords($context, $arguments, withSubjects: $schema !== null || $this->hasEditableColumns());
        $columns = $this->visibleColumns($selection);
        $sorts = array_values(array_diff($selection->sorts, array_keys($this->getColumns() ?? [])));
        [$controls, $checkboxes] = $this->toolbarActions === [] ? [[], []] : $this->selectionControls($context, $arguments, $records, $pagination, $selection, $resource, $query, $activeTab);

        $tabs = [];

        foreach ($this->tabs as $tabKey => $tab) {
            $tabs[] = $tab->getProps($context->inside(''), (string) $tabKey, fn (array $attributes): array => $this->evaluateAttributes($attributes, $context, ['tab' => $tab]));
        }

        return [
            ...$tabs === [] ? [] : ['tabs' => $tabs, 'activeTab' => $activeTab],
            ...$controls,
            'columns' => array_map(static fn (Column $column): array => [
                'name' => $column->getName(), 'label' => $column->getLabel($context), 'sortable' => in_array($column->getName(), $selection->sorts, true),
            ], $columns),
            ...($schema !== null ? $this->recordActionsProps($context) : []),
            'records' => array_map(fn (Record $record): array => [
                ...$this->renderRecord($context, $record, $selection, $columns, $subjects[$record->key] ?? null, $schema, isset($readOnly[$record->key])),
                ...($checkboxes[$record->key] ?? []),
            ], array_values($records)),
            ...$this->renderFilters($context, $selection),
            ...($sorts ? ['sorts' => array_map(static fn (string $name): array => [
                'name' => $name, 'label' => Str::ucfirst(str_replace(['-', '_'], ' ', Str::kebab($name))),
            ], $sorts)] : []),
            'sort' => $arguments['sort'] ?? null, 'direction' => $arguments['direction'] ?? 'asc',
            ...$pagination,
            'paginationPageOptions' => (($this->records !== null) && ! $this->isPaginated) ? [] : $selection->pageOptions,
            'hasRecordUrl' => $this->recordUrl !== null,
        ];
    }

    /**
     * @param  list<Column>  $columns
     * @return array<string, mixed>
     */
    private function renderRecord(Context $context, Record $record, ListSelection $selection, array $columns, ?SubjectScope $subject, ?Schema $actions, bool $readOnly): array
    {
        $cells = [];
        $canEdit = null;

        foreach ($columns as $column) {
            $display = $selection->recordFor($record, $column->getName());

            if (! $column instanceof EditableColumn) {
                $cells[] = $column->render($context, $display);

                continue;
            }

            $here = $context->withSubjectScope($subject);

            if ($subject === null || ! $column->canRead($here, $display)) {
                $cells[] = ['type' => $column->getType(), 'hidden' => true, 'props' => (object) []];

                continue;
            }

            $owner = $context->getResolvedComponent();
            $canEdit ??= ! $readOnly
                && ! $owner?->tree->isDisabled
                && ! ($owner?->isDisabled($context, $context->state) ?? $this->isDisabled($context))
                && ($subject->resource === null || ($subject->instance instanceof Model && $subject->resource->canEdit($subject->instance)));
            $cell = $column->render($here, $display);

            if (! $canEdit) {
                $cell['props']['disabled'] = true;
            }
            $cells[] = $cell;
        }

        return [
            'key' => (string) $record->key,
            'cells' => $cells,
            ...($subject !== null && $actions !== null ? $this->renderRecordActions($context, (string) $record->key, $subject, $actions) : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{list<Record>, array<string, mixed>, ListSelection, array<array-key, Model>, ?\Filament\Resources\Resource, ?Builder<Model>}
     */
    private function loadRecords(Context $context, array $filters, ?string $sort, string $direction, int $page, ?int $perPage, bool $opening, bool $useDefaults, ?string $cursor, ?string $activeTab, bool $withSubjects): array
    {
        $list = $this->defaults === null ? RecordList::make() : clone $this->defaults;
        $tab = $this->tabs[$activeTab] ?? null;
        $listName = $tab === null ? $this->listName : $tab->getList();
        $scope = ['table', request()->path(), $this->resourceSlug, $listName, $context->getComponentDefinitionPath(), $context->getContainer(), $activeTab];

        if ($this->query !== null) {
            $source = $context->evaluate($this->query, $this);
            $resource = $source instanceof Resource ? $source : null;
            $resource?->authorizeViewAny();
            $registeredTable = null;
            $registeredList = null;

            if ($resource !== null) {
                [$registeredTable, $registeredList] = $resource->resolveTableList($listName);

                if ($tab !== null) {
                    $list = $list->withDefaults($registeredList);
                }
            }

            $mode = $list->getPaginationMode();
            $list->paginationMode($mode);

            if ($resource !== null) {
                $getQuery = $resource->prepareListQuery($registeredList, $mode, $tab?->getModifyQueryUsing());
            } elseif ($source instanceof Builder) {
                $getQuery = fn (bool $withTrashed): Builder => $this->modelQuery($source, $mode, $withTrashed);
            } else {
                throw new LogicException('A table query must return an Eloquent builder.');
            }

            $prepared = $list->prepareFilters($filters, $context, $useDefaults);
            $query = $getQuery($prepared->withTrashed);
            $model = $query->getModel();

            if ($resource === null) {
                // Apply ownership outside the source's grouped conditions, including raw `OR` clauses.
                $context->scopeToTenant($query);
            }

            $bound = $this->getBoundAttributes();
            $requested = $bound;
            $requirements = [];
            $aggregates = [];

            foreach ($opening ? [] : ($this->getColumns() ?? []) as $column) {
                $paths = $column->getRequiredAttributes($context) ?? [];

                if ($column->readsRelationship()) {
                    $paths[] = $column->getName();
                }

                if (($aggregate = $column->getAggregate($context)) !== null) {
                    $aggregates[$column->getName()] = $aggregate;
                    $paths[] = $column->getName();
                }

                foreach ($paths as $name) {
                    $requirements[$column->getName()][$name] = true;
                    $requested[$name] ??= Attribute::make($name);
                }
            }

            $declared = [];
            $readable = $registeredTable !== null
                ? $resource->readableTableAttributes($model, $registeredTable, $requested, $aggregates, $declared)
                : $this->visibleAttributes($model, $requested);

            if ($registeredList?->hasExplicitOnly() && ($only = $registeredList->getOnly()) !== null) {
                $readable = array_intersect_key($readable, array_flip($only));
            }

            $attributes = array_intersect_key($readable, $bound);

            if (($only = $list->getOnly()) !== null) {
                $attributes = array_intersect_key($attributes, array_flip($only));
            }

            $selection = $list->select($attributes, $prepared, $sort, $direction, $page, $perPage, table: $this, tableContext: $context, model: $model, declared: $declared);
            $selection->columnInputs = $requirements;
            $inputs = clone $selection;
            $inputs->attributes += array_diff_key($this->viewableAttributes($readable), $bound);
            $inputs->aggregates = array_intersect_key($aggregates, $inputs->attributes);
            $relationships = null;

            foreach ($inputs->attributes as $name => $attribute) {
                $relationship = $inputs->aggregates[$name][1] ?? (str_contains($name, '.') ? strrchr($name, '.', true) : null);

                if ($relationship === null) {
                    continue;
                }

                $relationships ??= $resource?->getRelationships() ?? [];

                if (! in_array($relationship, $relationships, true)) {
                    unset($inputs->attributes[$name], $inputs->aggregates[$name]);
                }
            }

            $position = $inputs->resolveCursor([$query->getModel()::class, ...$scope], $page, $cursor);
            $this->applyListFilters($query, $inputs, true);
            $source = ! $opening && $resource !== null && $this->toolbarActions !== [] ? clone $query : null;
            $models = [];

            if ($withSubjects) {
                // Keep the full models server-side before pagination projects them into display records.
                if ($query->getQuery()->columns === null) {
                    $query->select($query->qualifyColumn('*'));
                }

                $query->afterQuery(static function (iterable $items) use (&$models): void {
                    foreach ($items as $item) {
                        if ($item instanceof Model && (is_string($key = $item->getKey()) || is_int($key))) {
                            $models[$key] = $item;
                        }
                    }
                });
            }

            $results = $this->paginateFilteredQuery($query, $inputs, $page, $position);

            return [array_values($results->items()), ListSelection::pagination($results), $selection, $models, $resource, $source];
        }

        if (! $this->isPaginated) {
            if ($page !== 1) {
                throw new InvalidSelection('page');
            }
            $list->paginated([10])->paginationMode(PaginationMode::Default);
        }

        $selection = $list->select($this->getBoundAttributes(), $filters, $sort, $direction, $page, $perPage, table: $this, tableContext: $context, useDefaults: $useDefaults);
        $position = $selection->resolveCursor($scope, $page, $cursor);
        $results = $context->evaluate($this->records, $this, [
            'filters' => $selection->values,
            'sort' => [$selection->sort, $selection->direction],
            'sortColumn' => $selection->sort,
            'sortDirection' => $selection->direction,
            'page' => $position?->encode() ?? $page,
            'paginationMode' => $selection->paginationMode,
            'recordsPerPage' => $selection->perPage,
        ]);

        if ($this->isPaginated !== ($results instanceof Paginator || $results instanceof CursorPaginator) || ! is_iterable($results)) {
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

        return [$rows, $this->isPaginated ? $selection->customPagination($results) : ['page' => 1, 'perPage' => $selection->perPage, 'total' => count($rows)], $selection, [], null, null];
    }

    /** @return array<string, mixed> */
    private function renderFilters(Context $context, ListSelection $selection): array
    {
        $fields = [];
        $indicators = [];

        foreach ($selection->filters as $name => $filter) {
            if ($filter instanceof QueryFilter) {
                $value = $selection->values[$name] ?? null;

                if ($value !== null) {
                    foreach ($filter->getIndicators(is_array($value) ? $value : ['isActive' => $value]) as $indicator) {
                        $indicators[] = [
                            'filter' => $name, 'label' => $indicator->getLabel(), 'removable' => $indicator->isRemovable(),
                            'removeField' => $indicator->getRemoveField(), 'color' => $indicator->getColor(),
                        ];
                    }
                }

                if ($filter instanceof Filter && $filter->hasForm()) {
                    continue;
                }
            }

            $fields[] = match (true) {
                $filter instanceof QueryFilter => $filter->getFormField(),
                $filter instanceof SelectFilter => Select::make($filter->getName())->placeholder(Localization::get('filament-tables::table.filters.select.placeholder'))->options($filter->getFormOptions()),
                default => TextInput::make($filter->getName()),
            };
        }

        return [
            'filters' => $fields === [] ? [] : Form::make('filters')->submitAction(false)->schema($fields)->render($context->forSurface(), 'filters')['schema'],
            'appliedFilters' => (object) $selection->appliedFilters,
            ...$selection->filterDrafts === [] ? [] : ['filterDrafts' => (object) $selection->filterDrafts],
            ...$selection->filterForms === [] ? [] : ['filterForms' => (object) $selection->filterForms],
            ...$indicators === [] ? [] : ['filterIndicators' => $indicators],
        ];
    }
}

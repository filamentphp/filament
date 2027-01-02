<?php

namespace Filament\Tables;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ActionRecords;
use Filament\Auth\ModelAuthorization;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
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
use Filament\Resources\Filters\TernaryFilter;
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListFilters;
use Filament\Resources\ListSelection;
use Filament\Resources\Pages\ListTab;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\RecordSelection;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Columns;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Method;
use Filament\Schemas\ResolvedComponent;
use Filament\Schemas\Slot;
use Filament\Schemas\Tree;
use Filament\Subject\SubjectScope;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Columns\EditableColumn;
use Filament\Tables\Columns\Layout\Component as Layout;
use Filament\Tables\Concerns\CanGroupRecords;
use Filament\Tables\Concerns\CanReorderRecords;
use Filament\Tables\Concerns\CanSearchRecords;
use Filament\Tables\Concerns\CanSummarizeRecords;
use Filament\Tables\Concerns\HasBulkActions;
use Filament\Tables\Concerns\HasColumnLayout;
use Filament\Tables\Concerns\HasHeader;
use Filament\Tables\Concerns\HasRecordActions;
use Filament\Tables\Concerns\HasRecordStyles;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;
use Throwable;

class Table extends Component
{
    use CanGroupRecords;
    use CanReorderRecords;
    use CanSearchRecords;
    use CanSummarizeRecords;
    use Concerns\HasRelationship;
    use HasBulkActions;
    use HasColumnLayout;
    use HasHeader;
    use HasRecordActions;
    use HasRecordStyles;
    use ReadsModels;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var Builder<covariant Model> | Closure | null */
    protected Builder | Closure | null $query = null;

    protected ?Closure $records = null;

    /** @var array<array-key, mixed> */
    protected array $arguments = [];

    /** @var Closure(list<string>): array<array-key, string|array{html:string, plain:string}> | null */
    private ?Closure $pickerLabels = null;

    /** @var list<string> */
    private array $initialSelection = [];

    /** @var Builder<Model>|null */
    private ?Builder $pickerQuery = null;

    /** @var array<string, Column> | null */
    protected ?array $tableColumns = null;

    /** @var list<ColumnGroup> */
    protected array $columnGroups = [];

    /** @var array<string, int> */
    protected array $columnGroupIndexes = [];

    protected ?RecordList $defaults = null;

    private ?RecordList $standaloneList = null;

    /** @var FiltersLayout | Closure(mixed ...): (FiltersLayout | null) | null */
    protected FiltersLayout | Closure | null $filtersLayout = null;

    /** @var int | array<string, int | null> | Closure(mixed ...): (int | array<string, int | null> | null) | null */
    protected int | array | Closure | null $filtersFormColumns = null;

    /** @var Closure(mixed ...): (Action | null | void) | null */
    protected ?Closure $filtersTriggerAction = null;

    protected bool | Closure $hasDeferredFilters = true;

    protected bool | Closure $areFilterIndicatorsHidden = false;

    private ?string $listName = null;

    /** @var array<string | int, ListTab> */
    private array $tabs = [];

    private ?string $defaultActiveTab = null;

    private ?string $resourceSlug = null;

    private ?string $pluralModelLabel = null;

    protected bool $isPaginated = false;

    protected bool | Closure | null $hasColumnManager = null;

    protected bool | Closure $hasReorderableColumns = false;

    protected bool | Closure $hasDeferredColumnManager = true;

    protected bool | Closure $persistsColumnsInSession = true;

    protected bool | Closure $persistsFiltersInSession = false;

    protected bool | Closure $isEmbeddable = true;

    protected Component | Closure | null $emptyState = null;

    protected string | Closure | null $emptyStateHeading = null;

    protected string | Closure | null $recordUrl = null;

    private bool $hasCustomRecordUrl = false;

    public static function make(): static
    {
        return app(static::class);
    }

    public function __clone(): void
    {
        parent::__clone();

        $this->headerActions = array_map(static fn ($action) => $action->copyForConfiguration(), $this->headerActions);
        $this->toolbarActions = array_map(static fn ($action) => $action->copyForConfiguration(), $this->toolbarActions);
        $this->recordActions = array_map(static fn ($action) => $action->copyForConfiguration(), $this->recordActions);

        if ($this->emptyState instanceof Component) {
            $this->emptyState = $this->emptyState->copyForConfiguration();
        }

        if ($this->hasColumnsLayout()) {
            $this->columns(array_map(static fn (Column | Layout $component) => clone $component, $this->columnsLayout));
        } elseif ($this->tableColumns !== null) {
            $this->tableColumns = array_map(static fn (Column $column): Column => clone $column, $this->tableColumns);
            $this->columnGroups = array_map(fn (ColumnGroup $group): ColumnGroup => (clone $group)->columns(array_map(fn (Column $column): Column => $this->tableColumns[$column->getName()], $group->getColumns())), $this->columnGroups);
        }

        if ($this->defaults !== null) {
            $this->defaults = clone $this->defaults;
        }
    }

    public function getType(): string
    {
        return 'table';
    }

    /** @param array<array-key, mixed> $arguments */
    public function arguments(array $arguments): static
    {
        $this->arguments = $arguments;

        return $this;
    }

    /** @return array<array-key, mixed> */
    public function getArguments(): array
    {
        return $this->arguments;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @param  list<string>  $initial
     * @param  Builder<Model>|null  $query
     * @param  Closure(list<string>): array<array-key, string|array{html:string, plain:string}>  $labels
     * @return array<string, mixed>
     *
     * @internal
     */
    public function getPickerRecords(Context $context, array $arguments, array $initial, ?Builder $query, Closure $labels): array
    {
        $this->tabs = [];
        $this->recordActions([])->recordUrl(null)->reorderable(null, false)
            ->headerActions([])->toolbarActions([])->persistColumnsInSession(false)
            ->selectCurrentPageOnly(false)->deselectAllRecordsWhenFiltered(false);
        $this->pickerLabels = $labels;
        $this->initialSelection = $initial;
        $this->pickerQuery = $query;

        if ($this->records === null) {
            $this->query ??= $query;
        }
        $this->validate();

        $result = $this->read($context, $arguments, controlsOnly: ($arguments['confirm'] ?? false) === true);

        return ($arguments['confirm'] ?? false) === true ? ['selectedOptions' => $result['selectedOptions']] : $result;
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
     * The trashed filter's value on the records this request last read: `null` hides deleted records, `'1'` includes them and `'0'` shows only them.
     *
     * @internal
     */
    public function getTrashedFilterState(Context $context): ?string
    {
        $key = $this->trashedFilterStateKey();
        $table = $context->wireRequest->table ?? null;

        // An action request checks visibility before it reads the table, so read the submitted filters first.
        $owner = array_find($context->getResolvedComponent()->ancestors ?? [], fn (ResolvedComponent $ancestor): bool => $ancestor->component === $this);

        if (! $context->request->attributes->has($key) && $table instanceof stdClass && $owner !== null && ($table->component ?? null) === $owner->key) {
            $table = json_decode(json_encode($table, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            assert(is_array($table));
            unset($table['key'], $table['selection']);
            $this->selectedRecords($this->tableActionContext($context->forComponent($this), $table), $table, controlsOnly: true);
        }

        $state = $context->request->attributes->get($key);

        return is_string($state) ? $state : null;
    }

    private function trashedFilterStateKey(): string
    {
        return 'filament.tables.trashed.' . spl_object_id($this);
    }

    /** @internal */
    public function getActionRecords(Context $context): ?ActionRecords
    {
        $source = $context->evaluate($this->query, $this);

        if ($source instanceof Resource) {
            return $source->getActionRecords();
        }

        if (! $source instanceof Builder) {
            return null;
        }

        [, , , , $query] = $this->prepareTableQuery($context, $source, tab: null);

        return app(ActionRecords::class, ['model' => $source->getModel(), 'query' => $query]);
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

    /** @param non-empty-array<string | int, ListTab> $tabs */
    public function listTabs(array $tabs, string $default): static
    {
        if (! isset($tabs[$default]) || array_any(array_keys($tabs), blank(...))) {
            throw new LogicException('List tabs need non-empty keys and a default tab from the list.');
        }

        $this->tabs = $tabs;
        $this->defaultActiveTab = $default;

        if ($this->resourceSlug !== null) {
            // The selected resource list supplies the defaults at read time.
            $this->defaults = null;
        }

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

    /** @param list<Column | ColumnGroup | Layout> | array<string, int | Closure | null> | int | Expression<mixed> | Closure | null $columns */
    public function columns(array | int | Expression | Closure | null $columns = 2): static
    {
        if (! is_array($columns)) {
            throw new LogicException('Expected a list of table columns.');
        }

        $this->tableColumns = [];
        $this->columnsLayout = [];
        $this->columnGroups = [];
        $this->columnGroupIndexes = [];
        // A columns layout has no headings, so its groups contribute only their columns.
        $hasLayout = array_any($columns, static fn (mixed $column): bool => $column instanceof Layout);
        $components = [];

        foreach ($columns as $column) {
            if ($column instanceof ColumnGroup) {
                foreach ($column->getColumns() as $child) {
                    // @phpstan-ignore instanceof.alwaysTrue (PHPDoc types aren't enforced at runtime, and a layout component here has no heading to join.)
                    if (! $child instanceof Column) {
                        throw new LogicException('A column group holds only columns.');
                    }

                    $components[] = $child;
                    $this->registerColumn($child);

                    if (! $hasLayout) {
                        $this->columnGroupIndexes[$child->getName()] = count($this->columnGroups);
                    }
                }

                if (! $hasLayout) {
                    $this->columnGroups[] = $column;
                }

                continue;
            }

            if (! $column instanceof Column && ! $column instanceof Layout) {
                throw new LogicException('Expected a list of table columns.');
            }

            $components[] = $column;
            $this->registerColumn($column);
        }

        if ($hasLayout) {
            $this->columnsLayout = $components;
        }

        return $this;
    }

    /** @return array<string, Column> | null */
    public function getColumns(): ?array
    {
        return $this->tableColumns;
    }

    /** @internal */
    public function getColumnGroupIndex(string $column): ?int
    {
        return $this->columnGroupIndexes[$column] ?? null;
    }

    public function columnManager(bool | Closure | null $condition = true): static
    {
        $this->hasColumnManager = $condition;

        return $this;
    }

    public function hasColumnManager(Context $context, ?bool $default = null): bool
    {
        if ($this->hasColumnsLayout()) {
            return false;
        }

        return (bool) ($context->evaluate($this->hasColumnManager, $this) ?? $default ?? (
            $this->hasReorderableColumns($context) || array_any($this->getColumns() ?? [], fn (Column $column): bool => $column->isToggleable($context, $this))
        ));
    }

    public function reorderableColumns(bool | Closure $condition = true): static
    {
        $this->hasReorderableColumns = $condition;

        return $this;
    }

    public function hasReorderableColumns(Context $context): bool
    {
        return $context->evaluateBoolean($this->hasReorderableColumns, $this);
    }

    public function deferColumnManager(bool | Closure $condition = true): static
    {
        $this->hasDeferredColumnManager = $condition;

        return $this;
    }

    public function hasDeferredColumnManager(Context $context): bool
    {
        return $context->evaluateBoolean($this->hasDeferredColumnManager, $this);
    }

    public function persistColumnsInSession(bool | Closure $condition = true): static
    {
        $this->persistsColumnsInSession = $condition;

        return $this;
    }

    public function persistsColumnsInSession(Context $context): bool
    {
        return $context->evaluateBoolean($this->persistsColumnsInSession, $this);
    }

    public function persistFiltersInSession(bool | Closure $condition = true): static
    {
        $this->persistsFiltersInSession = $condition;

        return $this;
    }

    public function persistsFiltersInSession(Context $context): bool
    {
        return $context->evaluateBoolean($this->persistsFiltersInSession, $this, parameters: ['ownerRecord' => $this->getOwnerRecord()]);
    }

    /** @internal */
    public function getTableSessionKey(Context $context): string
    {
        $user = Context::currentUser();
        $owner = $this->getOwnerRecord();

        return 'filament.tables.' . hash('sha256', serialize([
            $context->request->route('filamentPanel'), $context->getTenantIdentity(),
            $user === null ? null : [$user::class, $user->getAuthIdentifier()],
            $context->request->route()?->uri(), $context->getComponentDefinitionPath(), $this->getKey(),
            ...($owner === null ? [] : [$owner::class, $owner->getKey()]),
        ]));
    }

    /** @param list<BaseFilter> | Closure $filters */
    public function filters(array | Closure $filters, FiltersLayout | string | Closure | null $layout = null): static
    {
        ($this->defaults ??= RecordList::make())->filters($filters);

        if ($layout) {
            $this->filtersLayout(is_string($layout) ? FiltersLayout::from($layout) : $layout);
        }

        return $this;
    }

    public function filtersLayout(FiltersLayout | Closure | null $filtersLayout): static
    {
        $this->filtersLayout = $filtersLayout;

        return $this;
    }

    public function getFiltersLayout(Context $context): FiltersLayout
    {
        return $context->evaluate($this->filtersLayout, $this, ['table' => $this]) ?? FiltersLayout::Dropdown;
    }

    /** @param int | array<string, int | null> | Closure | null $columns */
    public function filtersFormColumns(int | array | Closure | null $columns): static
    {
        $this->filtersFormColumns = $columns;

        return $this;
    }

    /** @return int | array<string, int | null> | null */
    public function getFiltersFormColumns(Context $context): int | array | null
    {
        return $context->evaluate($this->filtersFormColumns, $this, ['table' => $this]);
    }

    public function filtersTriggerAction(?Closure $callback): static
    {
        $this->filtersTriggerAction = $callback;

        return $this;
    }

    public function getFiltersTriggerAction(Context $context): Action
    {
        $action = Action::make('openFilters')
            ->label(Localization::get('filament-tables::table.actions.filter.label'))
            ->iconButton()
            ->icon('tables::actions.filter')
            ->color('gray');

        return $context->evaluate($this->filtersTriggerAction, $this, ['action' => $action, 'table' => $this]) ?? $action;
    }

    public function deferFilters(bool | Closure $condition = true): static
    {
        $this->hasDeferredFilters = $condition;

        return $this;
    }

    public function hasDeferredFilters(Context $context): bool
    {
        return (bool) $context->evaluate($this->hasDeferredFilters, $this, ['table' => $this]);
    }

    public function hiddenFilterIndicators(bool | Closure $condition = true): static
    {
        $this->areFilterIndicatorsHidden = $condition;

        return $this;
    }

    public function list(RecordList $list): static
    {
        if ($this->resourceSlug !== null) {
            throw new LogicException('Define the list on the resource.');
        }

        $this->standaloneList = clone $list;
        $this->isPaginated = $this->defaults?->hasPaginationPageOptions() || $list->hasPaginationPageOptions();

        return $this;
    }

    private function resolveList(): RecordList
    {
        $overrides = $this->defaults ?? RecordList::make();

        return $this->standaloneList === null ? clone $overrides : $overrides->withDefaults($this->standaloneList);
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
        return $this->resolveList()->getPaginationMode();
    }

    /** @param array<int, mixed> | Closure $condition */
    public function paginated(array | Closure $condition): static
    {
        return $this->paginationPageOptions($condition);
    }

    /** @param array<int, mixed> | Closure | null $options */
    public function paginationPageOptions(array | Closure | null $options): static
    {
        $this->isPaginated = $options !== null || $this->standaloneList?->hasPaginationPageOptions();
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

        if ($this->headerActions !== []) {
            $slots[] = app(Slot::class, ['name' => 'headerActions', 'owner' => $this, 'allowsFields' => false])->schema($this->headerActions);
        }

        if ($this->toolbarActions !== []) {
            $slots[] = app(Slot::class, ['name' => 'toolbarActions', 'owner' => $this, 'allowsFields' => false])->schema($this->toolbarActions);
        }

        return [...$slots, ...parent::getSlots()];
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
        $this->hasCustomRecordUrl = true;

        return $this;
    }

    private function opensViewPage(Context $context): bool
    {
        if ($this->hasCustomRecordUrl || $this->recordAction !== null || $this->resourceSlug === null || ! Context::currentUser()) {
            return false;
        }

        $panel = Panel::fromRequest($context->request);
        $resource = $panel->getResource($this->resourceSlug);

        return ($resource->getPages()['view'] ?? null) instanceof ViewRecord;
    }

    private function hasRelationshipRecordUrl(): bool
    {
        return $this->tableRelationship !== null && $this->recordUrl !== null;
    }

    private function hasViewRoute(SubjectScope $subject): bool
    {
        return $subject->instance instanceof Model && $subject->resource?->canAccessRecordPage('view', $subject->instance);
    }

    /**
     * A row that links to the view page keeps that link instead of a default row action.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withViewLink(array $row, bool $linksToViewPage): array
    {
        if (! $linksToViewPage) {
            return $row;
        }

        unset($row['recordAction']);

        return [...$row, 'hasRecordUrl' => true];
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
        if ($this->standaloneList !== null) {
            throw new LogicException('Define the list on the resource.');
        }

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

        if ($this->query === null && ($this->tabs || $this->hasBulkActions($this->getSlots()))) {
            throw new LogicException('Bulk actions and list tabs require a table query.');
        }

        foreach ($this->getColumns() as $column) {
            if ($column instanceof EditableColumn) {
                $column->validateField();
            }
        }
    }

    public function getMethods(): array
    {
        return [...parent::getMethods(),
            ...$this->tabs === [] ? [] : ['getTabBadges' => Method::make($this->getTabBadges(...))],
            ...$this->reorderColumn === null ? [] : ['reorderTable' => Method::isolated($this->reorderTable(...))],
            ...! $this->isRelationshipReadOnly && $this->hasEditableColumns() ? ['updateTableColumnState' => Method::isolated($this->updateTableColumnState(...))] : [],
            ...! $this->isRelationshipReadOnly && array_any($this->getColumns() ?? [], static fn (Column $column): bool => $column instanceof EditableColumn && $column->searchesOptions()) ? ['searchTableColumnOptions' => Method::make(function (Context $context, array $arguments): mixed {
                [$column, $here, $display] = $this->editableCell($context, $arguments);

                if (! is_array($arguments['arguments'] ?? null)) {
                    abort(404);
                }

                return $column->searchOptions($here, $display, $arguments['arguments']);
            })] : [],
            'getRecords' => Method::make(function (Context $context, array $arguments): array {
                $result = $this->read($context, $arguments);

                if ($result['records'] === [] || count($context->getChildComponents()) > 1) {
                    $slots = $context->renderChildren();

                    if ($result['records'] === []) {
                        $result['emptyState'] = array_slice($slots, 0, 1);
                    }

                    if (count($slots) > 1) {
                        $result['layoutSlots'] = array_slice($slots, 1);
                    }
                }

                if ($context->request->hasSession() && $this->persistsFiltersInSession($context)) {
                    $context->request->session()->put($this->getTableSessionKey($context) . '.filters', (array) $result['appliedFilters']);
                }

                return $result;
            }),
            ...$this->getRowActions() === [] ? [] : ['getRecord' => Method::make($this->getRecord(...))],
            'searchTableFilterOptions' => Method::make($this->searchTableFilterOptions(...)),
            'openRecord' => Method::make(function (Context $context, array $arguments): string {
                if (array_key_exists('column', $arguments)) {
                    return $this->openCellUrl($context, $arguments);
                }

                $view = $this->opensViewPage($context);
                [$records, , $selection, $subjects, $resource] = $this->selectedRecords($context, $arguments, true, withSubjects: $view || $this->hasRelationshipRecordUrl());
                $key = $arguments['key'] ?? null;

                if ($view && is_string($key) && isset($subjects[$key]) && $resource !== null && $this->hasViewRoute($subjects[$key])) {
                    return $resource->getUrl('view', ['record' => $subjects[$key]->instance]);
                }

                if (! is_string($key) || ! isset($records[$key]) || $this->recordUrl === null || ($this->tableRelationship !== null && ! isset($subjects[$key]))) {
                    abort(404);
                }

                $destination = $context->evaluate($this->recordUrl, $this, ['record' => $selection->recordFor($records[$key])]);

                return is_string($destination) && $destination !== '' ? $destination : abort(404);
            }),
        ];
    }

    public function getProps(Context $context): array
    {
        if ($this->query === null && $this->hasBulkActions($context->getChildComponents(), $context)) {
            throw new LogicException('Bulk actions and list tabs require a table query.');
        }

        if (($filters = $this->getSessionFilters($context)) !== null) {
            // Query builder rules need both the original JSON objects and the decoded arrays.
            $restored = clone $context;
            $restored->wireRequest = (object) ['arguments' => (object) ['filters' => (object) $filters]];

            try {
                return $this->read($restored, ['filters' => json_decode(json_encode($filters, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR)]);
            } catch (ValidationException $exception) {
                if (! self::rejectsOnlyFilters($exception)) {
                    throw $exception;
                }

                $context->request->session()->forget($this->getTableSessionKey($context) . '.filters');
            }
        }

        return $this->read($context, []);
    }

    /** @return array<array-key, mixed> | null */
    private function getSessionFilters(Context $context): ?array
    {
        $filters = $context->request->hasSession() && $this->persistsFiltersInSession($context)
            ? $context->request->session()->get($this->getTableSessionKey($context) . '.filters')
            : null;

        return is_array($filters) ? $filters : null;
    }

    private static function rejectsOnlyFilters(ValidationException $exception): bool
    {
        return array_all(array_keys($exception->errors()), static fn (string $field): bool => str_starts_with($field, 'arguments.filters'));
    }

    /**
     * Resolves a cell's URL when it is clicked, after checking that the row and column are still shown.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    private function openCellUrl(Context $context, array $arguments): string
    {
        $key = $arguments['key'] ?? null;
        $name = $arguments['column'];
        $column = is_string($name) ? ($this->getColumns()[$name] ?? null) : null;

        if (! is_string($key) || ! $column?->hasUrl() || (($arguments['reordering'] ?? false) === true) || ($this->pickerLabels !== null)) {
            abort(404);
        }

        unset($arguments['columnManager']);
        $related = $this->tableRelationship !== null;
        [$records, , $selection, $subjects, , , , , $manager] = $this->selectedRecords($context, $arguments, opening: true, withSubjects: $related, rendering: true);

        if (! isset($records[$key], $manager->visible[$name]) || ($related && ! isset($subjects[$key]))) {
            abort(404);
        }

        $targets = $this->getCellTargets($context, $records[$key], $selection, [$column], $this->getHiddenColumns($context, $selection->recordFor($records[$key])));

        return $targets[$name]['url'] ?? abort(404);
    }

    /**
     * What clicking each shown cell does instead of the row's URL or action, by column name.
     *
     * @param  list<Column>  $columns
     * @param  array<string, mixed>  $hidden
     * @return array<string, array{url: string, openUrlInNewTab: bool} | array{action: Action} | array{clickDisabled: true}>
     */
    private function getCellTargets(Context $context, Record $record, ListSelection $selection, array $columns, array $hidden): array
    {
        $targets = [];

        foreach ($columns as $column) {
            $name = $column->getName();

            // Editable cells keep their own click.
            if (isset($hidden[$name]) || $column instanceof EditableColumn) {
                continue;
            }

            $display = $selection->recordFor($record, $name);

            if ($column->isClickDisabled($context, $display)) {
                $targets[$name] = ['clickDisabled' => true];
            } elseif ($column->hasUrl() && (($url = $column->getUrl($context, $display)) !== null)) {
                $targets[$name] = ['url' => $url, 'openUrlInNewTab' => $column->shouldOpenUrlInNewTab($context, $display)];
            } elseif (($action = $column->getAction()) !== null) {
                $targets[$name] = ['action' => $action];
            }
        }

        return $targets;
    }

    /**
     * Renders one row, even from another page, so a dialog link can open its action.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array{record: array<string, mixed> | null}
     */
    private function getRecord(Context $context, array $arguments): array
    {
        $key = $arguments['key'] ?? null;

        if (! is_string($key)) {
            abort(404);
        }

        [$records, , $selection, $subjects, , , , $readOnly, $manager] = $this->selectedRecords($context, $arguments, opening: true, withSubjects: true, rendering: true);
        $subject = $subjects[$key] ?? null;

        if ($subject === null) {
            return ['record' => null];
        }

        assert($manager instanceof ColumnManager);
        $trashed = $subject->instance instanceof Model && Resource::isRecordTrashed($subject->instance);

        return ['record' => $this->renderRecord($context, $records[$key], $selection, array_values($manager->visible), $subject, Schema::from($this->getRecordActions()), $this->isRelationshipReadOnly || $trashed || isset($readOnly[$key]))];
    }

    /**
     * Searches or pages the options of a relationship filter that the caller's list offers.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    private function searchTableFilterOptions(Context $context, array $arguments): mixed
    {
        $name = $arguments['filter'] ?? null;
        $method = $arguments['method'] ?? null;
        $input = $arguments['arguments'] ?? [];

        if (! is_string($name) || ! in_array($method, ['search', 'optionsPage'], true) || ! is_array($input)) {
            abort(404);
        }

        // Select methods take named arguments.
        $input = array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY);

        [, $selection] = $this->resolveQuery($context, [], sort: null, direction: 'asc', page: 1, perPage: null, arguments: ['filters' => []], tab: null);
        $filter = $selection->filters[$name] ?? null;

        if (! $filter instanceof SelectFilter || ! $filter->hasRelationship()) {
            abort(404);
        }

        $form = Form::make('filters')->submitAction(false)->schema([$filter->getFormField()]);

        return $form->call($context->forSurface(), 'filters', ['component' => "filters.{$name}", 'method' => $method, 'arguments' => $input, 'state' => [], 'updated' => [], 'old' => []])['result'];
    }

    /**
     * A dialog link can name a record on any page of the filtered list.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    private function linkedRecordKey(bool $opening, ?TableReordering $reordering, array $arguments): ?string
    {
        $key = $arguments['key'] ?? null;

        return $opening && ($reordering === null) && is_string($key) && (($arguments['linked'] ?? false) === true) ? $key : null;
    }

    private function getTabBadges(Context $context): object
    {
        $source = $context->evaluate($this->query, $this);
        $badges = [];

        foreach ($this->tabs as $key => $tab) {
            if ($tab->hasBadge($context)) {
                [$resource, , , , $getQuery] = $this->prepareTableQuery($context, $source, $tab, PaginationMode::Default);

                if ($getQuery === null) {
                    throw new LogicException('List tab badges require a model-backed table.');
                }

                $query = $getQuery(false);
                $this->restrictTableQuery($query, $context, $resource, PaginationMode::Default, $this->allowsDuplicates($context));
                $badges[$key] = (string) $query->count();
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
     * @internal
     *
     * @return array<string, mixed>
     */
    public function resolveTableFilters(Context $context): array
    {
        $table = json_decode(json_encode($context->wireRequest->table ?? null, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($table) || array_key_exists('key', $table) || array_key_exists('selection', $table)) {
            abort(404);
        }

        $context = $this->tableActionContext($context->forComponent($this), $table);

        return $this->selectedRecords($context, $table, controlsOnly: true)[2]->values;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array{array<string, mixed>, ?string, string, int, ?int, ?string, ?string}
     */
    private function selectionInput(Context $context, array $arguments): array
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

        return [$filters, $sort, $direction, $page, $perPage, $cursor, $activeTab];
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array{array<array-key, Record>, array<string, mixed>, ListSelection, array<array-key, SubjectScope>, ?\Filament\Resources\Resource, ?Builder<Model>, ?string, array<array-key, SubjectScope>, ?ColumnManager}
     */
    private function selectedRecords(Context $context, array $arguments, bool $opening = false, bool $withSubjects = false, bool $keyed = false, bool $rendering = false, bool $controlsOnly = false, ?TableReordering $reordering = null): array
    {
        [$filters, $sort, $direction, $page, $perPage, $cursor, $activeTab] = $this->selectionInput($context, $arguments);

        if ($keyed && ($arguments['reordering'] ?? false) === true) {
            $reordering = $this->resolveReordering($context) ?? abort(403);
        }

        try {
            if ($reordering && ! $reordering->paginated && $page !== 1) {
                throw new InvalidSelection('page');
            }
            [$rows, $pagination, $selection, $models, $resource, $query, $manager] = $this->loadRecords($context, $filters, $sort, $direction, $page, $perPage, $opening, $cursor, $activeTab, $withSubjects, $arguments, $rendering, $controlsOnly, $reordering);

            if (! $opening && ! $keyed && ! $controlsOnly && ($rows === []) && (($page > 1) || ($cursor !== null))) {
                $lastPage = is_int($pagination['total'] ?? null) ? max(1, (int) ceil($pagination['total'] / $selection->perPage)) : 1;

                if (($cursor !== null) || ($page > $lastPage)) {
                    $cursor = null;
                    [$rows, $pagination, $selection, $models, $resource, $query, $manager] = $this->loadRecords($context, $filters, $sort, $direction, $lastPage, $perPage, $opening, cursor: null, activeTab: $activeTab, withSubjects: $withSubjects, arguments: $arguments, rendering: $rendering, reordering: $reordering);
                }
            }
        } catch (InvalidSelection $exception) {
            throw ValidationException::withMessages(['arguments.' . $exception->field => $exception->getMessage()]);
        }

        $records = [];
        $subjects = [];
        $readOnly = [];
        $withSubjects = $withSubjects || $manager?->hasEditableColumns;

        foreach ($rows as $row) {
            if (((string) $row->key === '') || isset($records[$row->key])) {
                throw new LogicException('Table records need unique, non-empty keys.');
            }
            $records[$row->key] = $row;

            if ($withSubjects && ($reordering?->saving || (! $opening && ! $keyed) || ((string) $row->key === ($arguments['key'] ?? null)))) {
                $record = $this->query === null ? $row : $models[$row->key];

                if ($resource !== null && $record instanceof Model) {
                    if ($reordering?->saving) {
                        $resource->authorizeView($record);
                    } elseif (! $resource->canView($record)) {
                        continue;
                    }
                } elseif ($this->tableRelationship !== null && ! $reordering?->saving && ModelAuthorization::inspect('view', $record, callback: null)->denied()) {
                    continue;
                }

                $subjects[$row->key] = new SubjectScope($record::class, $record, $context->getSubjectScope(), $resource);

                if (! $opening && $record instanceof Model && Resource::isRecordTrashed($record)) {
                    $readOnly[$row->key] = $subjects[$row->key];
                }
            }
        }

        // A resource can share reads while the panel still limits form writes to the tenant's models.
        if ($subjects && $resource && $resource->getSource() === null && ($manager?->hasEditableColumns || $reordering?->saving) && $context->getTenantIdentity() !== null) {
            $panel = Panel::fromRequest($context->request);
            $model = $resource->getModel();

            if ((! $resource->isScopedToTenant() || $resource->getTenantOwnershipRelationshipName() !== $panel->getTenantOwnershipRelationshipName($model))
                && $panel->getTenantOwnershipForModel($model, $context->request) !== null) {
                $keys = $selection->hasDuplicateLinks ? array_intersect_key($selection->relatedKeys, $subjects) : array_keys($subjects);
                $owned = $context->newQuery($model)->whereKey(array_values($keys))->toBase()->pluck(app($model)->getKeyName())->flip();

                foreach ($subjects as $key => $subject) {
                    if (! $owned->has($selection->relatedKeys[$key] ?? $key)) {
                        $readOnly[$key] = $subject;
                    }
                }
            }
        }

        if ($reordering) {
            /** @var array<array-key, Model> $models Source-backed resources cannot be reordered. */
            $reordering->capture($context, $this->getTableSessionKey($context), $activeTab, $activeTab === null ? $this->listName : $this->tabs[$activeTab]->getList(), $selection, is_int($pagination['page'] ?? null) ? $pagination['page'] : 1, $records, $models);
        }

        return [$records, [...$pagination, ...($cursor !== null ? ['cursor' => $cursor] : [])], $selection, $subjects, $resource, $query, $activeTab, $readOnly, $manager];
    }

    /**
     * Resolves a row for an action, with the record actions and the actions of the cells the row shows.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $table
     * @return array{Model | Record | null, list<Action | ActionGroup>}
     */
    public function resolveRow(Context $context, array $table): array
    {
        abort_if(array_key_exists('selection', $table), 404);
        $key = $table['key'] ?? null;

        if (! is_string($key)) {
            return [null, []];
        }

        $cellActions = ($table['reordering'] ?? false) === true ? [] : $this->getCellActions();
        unset($table['columnManager']);
        [$records, , $selection, $subjects, , , , , $manager] = $this->selectedRecords($this->tableActionContext($context, $table), $table, opening: true, withSubjects: true, rendering: $cellActions !== []);

        $record = $subjects[$key]->instance ?? null;
        $record = $record instanceof Model || $record instanceof Record ? $record : null;

        if ($cellActions !== []) {
            assert($manager instanceof ColumnManager);
            $visible = array_values(array_intersect_key($manager->visible, $cellActions));
            // A removed row can still report its action's result, so its cells keep their actions.
            $cellActions = isset($records[$key])
                ? array_column(array_filter($this->getCellTargets($context, $records[$key], $selection, $visible, $this->getHiddenColumns($context, $selection->recordFor($records[$key]))), static fn (array $target): bool => isset($target['action'])), 'action')
                : array_map(static fn (Column $column): ?Action => $column->getAction(), $visible);
        }

        return [$record, [...$this->getRecordActions(), ...array_values(array_filter($cellActions))]];
    }

    private function hasEditableColumns(): bool
    {
        return array_any($this->getColumns() ?? [], static fn (Column $column): bool => $column instanceof EditableColumn);
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array{columns?: list<string>, record: array<string, mixed> | null, reload?: true}
     */
    private function updateTableColumnState(Context $context, array $arguments): array
    {
        if (! array_key_exists('input', $arguments)) {
            abort(404);
        }

        [$column, $here, $display, $subject, $key, $selection] = $this->editableCell($context, $arguments);
        $column->updateState($here, $subject->resource, $display, $arguments['input']);

        try {
            $reload = $selection->hasDuplicateLinks ? ['reload' => true] : [];
            [$records, $pagination, $selection, $subjects, $resource, $query, $activeTab, $readOnly, $manager] = $this->selectedRecords($context, $arguments, withSubjects: true, keyed: true, rendering: true);

            if (! isset($subjects[$key])) {
                return [...$reload, 'record' => null];
            }

            assert($manager instanceof ColumnManager);
            $columns = array_values($manager->visible);
            $actions = $this->getRecordActions();
            [, $checkboxes] = $this->selectionControls($context, [], [$key => $records[$key]], $pagination, $selection, $resource, $query, $activeTab);

            return [
                ...$reload,
                'columns' => array_map(static fn (Column $column): string => $column->getName(), $columns),
                'record' => [
                    ...$this->withViewLink($this->renderRecord($context, $records[$key], $selection, $columns, $subjects[$key], $actions === [] ? null : Schema::from($actions), isset($readOnly[$key]), cellTargets: ($arguments['reordering'] ?? false) !== true), $this->hasRelationshipRecordUrl() || ($this->opensViewPage($context) && $this->hasViewRoute($subjects[$key]))),
                    ...($checkboxes[$key] ?? []),
                ],
            ];
        } catch (Throwable $exception) {
            throw new AfterSaveException('The table row could not be refreshed after saving.', previous: $exception);
        }
    }

    /**
     * The editable cell that `key` and `column` name, in the context of its row's subject, after checking the user may edit it.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array{EditableColumn, Context, Record, SubjectScope, string, ListSelection}
     */
    private function editableCell(Context $context, array $arguments): array
    {
        $key = $arguments['key'] ?? null;
        $name = $arguments['column'] ?? null;

        if (! is_string($key) || ! is_string($name) || array_key_exists('selection', $arguments)) {
            abort(404);
        }

        $column = $this->getColumns()[$name] ?? null;

        if (! $column instanceof EditableColumn) {
            abort(404);
        }

        unset($arguments['columnManager']);
        [$records, , $selection, $subjects, , , , $readOnly, $manager] = $this->selectedRecords($context, $arguments, keyed: true, rendering: true);
        $subject = $subjects[$key] ?? abort(404);
        $here = $context->withSubjectScope($subject);
        abort_unless(isset($manager->visible[$name]), 404);
        abort_if(isset($this->getHiddenColumns($context, $selection->recordFor($records[$key]))[$name]), 404);
        $display = $selection->recordFor($records[$key], $name);
        abort_if(isset($readOnly[$key]) || ! $column->canRead($here, $display), 404);

        if ($subject->instance instanceof Model || $subject->instance instanceof Record) {
            $subject->resource?->authorizeEdit($subject->instance);
        }

        return [$column, $here, $display, $subject, $key, $selection];
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function read(Context $context, array $arguments, bool $controlsOnly = false): array
    {
        $requested = ! $controlsOnly && ($arguments['reordering'] ?? false) === true;
        $reordering = $requested ? $this->resolveReordering($context) : null;
        $actions = $controlsOnly || $reordering ? [] : $this->getRecordActions();
        $schema = $actions === [] ? null : Schema::from($actions);
        $view = ! $controlsOnly && ! $reordering && $this->opensViewPage($context);
        $relationshipUrl = ! $controlsOnly && ! $reordering && $this->hasRelationshipRecordUrl();
        $cellTargets = ! $controlsOnly && ! $reordering && $this->pickerLabels === null;
        $cellSubjects = $cellTargets && ($this->getCellActions() !== [] || ($this->tableRelationship !== null && array_any($this->getColumns() ?? [], static fn (Column $column): bool => $column->hasUrl())));
        [$records, $pagination, $selection, $subjects, $resource, $query, $activeTab, $readOnly, $manager] = $this->selectedRecords($context, $arguments, withSubjects: $schema !== null || $view || $relationshipUrl || $cellSubjects, rendering: true, controlsOnly: $controlsOnly, reordering: $reordering);
        $available = $controlsOnly || $requested ? $reordering : $this->resolveReordering($context, source: $resource ?? $query);
        assert($manager instanceof ColumnManager);
        $columns = array_values($manager->visible);
        $sorts = [];

        foreach ($selection->sorts as $name) {
            if (! isset($this->tableColumns[$name])) {
                $sorts[] = ['name' => $name, 'label' => Str::ucfirst(str_replace(['-', '_'], ' ', Str::kebab($name)))];
            } elseif (($controlsOnly || (($arguments['sort'] ?? null) === $name)) && ! isset($manager->visible[$name]) && isset($manager->labels[$name])) {
                $sorts[] = ['name' => $name, 'label' => $manager->labels[$name]];
            }
        }

        [$controls, $checkboxes] = $this->selectionControls($context, $arguments, $records, $pagination, $selection, $resource, $query, $activeTab);

        if ($this->pickerLabels !== null) {
            $records = array_intersect_key($records, $checkboxes);
        }
        $search = $selection->search;

        $tabs = [];

        foreach ($this->tabs as $tabKey => $tab) {
            $tabs[] = $tab->getProps($context->inside(''), (string) $tabKey, fn (array $attributes): array => $this->evaluateAttributes($attributes, $context, ['tab' => $tab]));
        }

        if ($available) {
            $owner = $context->getResolvedComponent();
            $action = $this->getReorderRecordsTriggerAction($context, $reordering !== null);
            $tree = new Tree([$action], $context, $context->state, $owner->key ?? $this->getKey(), parent: $owner);
            $trigger = $tree->render($context, $context->state, $owner)[0];
        }

        // Only groups with a shown or listed column reach the browser, numbered in the order they appear.
        $groups = [];
        $groupNumbers = [];
        $group = function (string $name) use ($context, &$groups, &$groupNumbers): array {
            $index = $this->getColumnGroupIndex($name);

            if ($index === null) {
                return [];
            }

            if (! isset($groupNumbers[$index])) {
                $groupNumbers[$index] = count($groups);
                $groups[] = $this->columnGroups[$index]->getHeaderProps($context, $this);
            }

            return ['group' => $groupNumbers[$index]];
        };

        foreach ($columns as $column) {
            if ($column instanceof EditableColumn) {
                $cells = [];

                foreach ($records as $record) {
                    $here = isset($subjects[$record->key]) ? $context->withSubjectScope($subjects[$record->key]) : null;
                    $display = $selection->recordFor($record, $column->getName());

                    if ($here !== null && $column->canRead($here, $display)) {
                        $cells[] = [$here, $display];
                    }
                }

                $column->prepareCells($cells);
            }
        }

        $rows = [];

        foreach (array_values($records) as $index => $record) {
            $rows[] = [
                ...$this->withViewLink($this->renderRecord($context, $record, $selection, $columns, $subjects[$record->key] ?? null, $schema, $this->pickerLabels !== null || $this->isRelationshipReadOnly || isset($readOnly[$record->key]), $this->rowLoop($index, count($records)), $cellTargets), isset($subjects[$record->key]) && ($relationshipUrl || ($view && $this->hasViewRoute($subjects[$record->key])))),
                ...($checkboxes[$record->key] ?? []),
            ];
        }

        $result = [
            ...$this->headerProps($context),
            ...$tabs === [] ? [] : ['tabs' => $tabs, 'activeTab' => $activeTab],
            ...isset($trigger) && ! ($trigger['hidden'] ?? false) ? ['reorderRecordsTriggerAction' => $trigger] : [],
            ...$reordering ? ['reordering' => true, 'reorderToken' => $reordering->token] : [],
            ...$controls,
            ...$manager->props === null ? [] : ['columnManager' => [...$manager->props, 'columns' => array_map(static fn (array $item): array => [...$item, ...$group($item['name'])], $manager->props['columns'])]],
            ...$this->hasColumnsLayout() ? ['hasColumnsLayout' => true] : ($context->evaluateBoolean($this->isStackedOnMobile, $this, parameters: ['table' => $this]) ? ['stackedOnMobile' => true] : []),
            ...$this->isStriped($context) ? ['striped' => true] : [],
            'columns' => array_map(fn (Column $column): array => [
                'name' => $column->getName(), 'label' => $manager->labels[$column->getName()], 'sortable' => in_array($column->getName(), $selection->sorts, true),
                ...$this->hasColumnsLayout() ? [] : [...$column->getLayoutProps($context, $this), ...$column->getColumnProps($context, $this), ...$group($column->getName())],
                ...isset($search->individual[$column->getName()]) ? ['individuallySearchable' => true] : [],
            ], $columns),
            ...$groups !== [] ? ['columnGroups' => $groups] : [],
            ...($schema !== null ? $this->recordActionsProps($context) : []),
            ...$search?->enabled ? ['searchable' => true, 'searchPlaceholder' => $this->getSearchPlaceholder($context)] : [],
            ...($search?->enabled || $search?->individual) ? ['searchDebounce' => $this->getSearchDebounce($context), 'searchOnBlur' => $this->isSearchOnBlur($context)] : [],
            ...($search?->search !== null) ? ['search' => $search->search] : [],
            ...$search?->columnSearches ? ['columnSearches' => (object) $search->columnSearches] : [],
            'records' => $rows,
            ...$selection->summaries,
            ...$this->renderFilters($context, $selection),
            ...$this->renderGrouping($context, $selection),
            ...($sorts !== [] ? ['sorts' => $sorts] : []),
            'sort' => $arguments['sort'] ?? null, 'direction' => $arguments['direction'] ?? 'asc',
            ...$pagination,
            'paginationPageOptions' => (($this->records !== null) && ! $this->isPaginated) || ($reordering && ! $reordering->paginated) ? [] : $selection->pageOptions,
            'hasRecordUrl' => ! $reordering && $this->recordUrl !== null && $this->tableRelationship === null,
        ];

        if (array_key_exists('columnManager', $arguments)) {
            $manager->persist();
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     *
     * @internal
     */
    public function getControls(Context $context): array
    {
        return $this->read($context, [], controlsOnly: true);
    }

    /**
     * @param  list<Column>  $columns
     * @return array<string, mixed>
     */
    private function renderRecord(Context $context, Record $record, ListSelection $selection, array $columns, ?SubjectScope $subject, ?Schema $actions, bool $readOnly, ?stdClass $rowLoop = null, bool $cellTargets = true): array
    {
        $cells = [];
        $canEdit = null;
        $layoutRecord = $selection->recordFor($record);
        $hidden = $this->getHiddenColumns($context, $layoutRecord, $rowLoop);
        $shown = [];

        foreach ($columns as $column) {
            if (isset($hidden[$column->getName()])) {
                $cells[] = ['type' => $column->getType(), 'hidden' => true, 'props' => (object) []];

                continue;
            }

            $display = $selection->recordFor($record, $column->getName());

            if (! $column instanceof EditableColumn) {
                $shown[$column->getName()] = true;
                $cells[] = $column->render($context, $display);

                continue;
            }

            $here = $context->withSubjectScope($subject);

            if ($subject === null || ! $column->canRead($here, $display)) {
                $cells[] = ['type' => $column->getType(), 'hidden' => true, 'props' => (object) []];

                continue;
            }

            $shown[$column->getName()] = true;
            $owner = $context->getResolvedComponent();
            $canEdit ??= ! $readOnly
                && ! $owner?->tree->isDisabled
                && ! ($owner?->isDisabled($context, $context->state) ?? $this->isDisabled($context))
                && ($subject->resource === null || (($subject->instance instanceof Model || $subject->instance instanceof Record) && $subject->resource->canEdit($subject->instance)));
            $cell = $column->render($here, $display);

            if (! $canEdit) {
                $cell['props']['disabled'] = true;
            }
            $cells[] = $cell;
        }

        $targets = [];
        $cellActions = [];

        foreach ($cellTargets ? $this->getCellTargets($context, $record, $selection, $columns, $hidden) : [] as $name => $target) {
            if (! isset($shown[$name])) {
                continue;
            }

            if (isset($target['action'])) {
                if ($subject !== null) {
                    $cellActions[$name] = $target['action'];
                }
            } elseif (isset($target['url'])) {
                // A relation manager links only the rows the user may view, as its row URLs do.
                if ($this->tableRelationship === null || $subject !== null) {
                    $targets[$name] = ['url' => true, ...$target['openUrlInNewTab'] ? ['openUrlInNewTab' => true] : []];
                }
            } else {
                $targets[$name] = $target;
            }
        }

        if ($cellActions !== []) {
            foreach ($this->renderCellActions($context, (string) $record->key, $subject, $cellActions) as $name => $node) {
                $targets[$name] = ['action' => $node];
            }
        }

        $columnVisibility = [];

        if (! $this->hasColumnsLayout()) {
            foreach ($columns as $column) {
                if (isset($shown[$column->getName()]) && $column->hasDynamicBreakpoints()) {
                    $columnVisibility[$column->getName()] = (object) $column->getLayoutProps($context, $this, $layoutRecord, $rowLoop);
                }
            }
        }

        return [
            'key' => (string) $record->key,
            'cells' => $cells,
            ...$this->getRecordStyleProps($context, $layoutRecord),
            ...($record->group === null ? [] : ['group' => $record->group]),
            ...$columnVisibility !== [] ? ['columnVisibility' => (object) $columnVisibility] : [],
            ...$targets !== [] ? ['cellTargets' => (object) $targets] : [],
            ...$this->hasColumnsLayout() ? ['layout' => $this->renderLayout($this->columnsLayout, $context, $layoutRecord, $rowLoop, $shown)] : [],
            ...($subject !== null && $actions !== null ? $this->renderRecordActions($context, (string) $record->key, $subject, $actions) : []),
        ];
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $state
     */
    public function filteredQuery(Context $context, ?Resource $resource, array $state, bool $selected, ?RecordSelection $records = null, bool $visibleOnly = false): TableQuery
    {
        $context = $this->tableActionContext($context->forComponent($this), $state);
        [$filters, $sort, $direction, , , , $activeTab] = $this->selectionInput($context, $state);
        $tab = $this->tabs[$activeTab] ?? null;
        $listName = $tab === null ? $this->listName : $tab->getList();

        try {
            [$query, $selection, $source, $list, $registeredTable] = $this->resolveQuery($context, $filters, $sort, $direction, 1, perPage: null, arguments: $state, tab: $tab);

            if ($query === null || $source !== $resource) {
                abort(404);
            }

            if ($records !== null) {
                $query = $records->query($resource);
            } elseif (! $selected || $context->evaluateBoolean($this->shouldDeselectAllRecordsWhenFiltered, $this) || $context->evaluateBoolean($this->selectsCurrentPageOnly, $this)) {
                $this->applyListFilters($query, $selection, true);
            }
            $this->applyListOrder($query, $selection, $selection->direction);
            $manager = $visibleOnly ? app(ColumnManager::class, ['context' => $context, 'selection' => $selection, 'table' => $this, 'arguments' => $state, 'forExport' => true]) : null;
        } catch (InvalidSelection $exception) {
            throw ValidationException::withMessages(['table.' . $exception->field => $exception->getMessage()]);
        }

        return new TableQuery($query, $selection, $registeredTable, $list, $listName, $activeTab, $selected ? $this->selectableRecord($context, $selection) : null, $manager);
    }

    /**
     * @internal
     *
     * The query of the records the table lists for its tab, filters and searches in `$sent`, or for the filters it restores from the session without one. Errors are reported under `$field`.
     *
     * @return Builder<Model>
     */
    public function getPageQuery(Context $context, ?stdClass $sent, string $field): Builder
    {
        try {
            if ($sent === null && ($filters = $this->getSessionFilters($context)) !== null) {
                try {
                    return $this->readPageQuery($context, (object) ['filters' => (object) $filters]);
                } catch (ValidationException $exception) {
                    // The table forgets filters that no longer validate, so read what it shows instead.
                    if (! self::rejectsOnlyFilters($exception)) {
                        throw $exception;
                    }
                }
            }

            return $this->readPageQuery($context, (object) array_intersect_key((array) ($sent ?? []), array_flip(['tab', 'filters', 'search', 'columnSearches'])));
        } catch (ValidationException $exception) {
            // The table reports errors in its own arguments, which this state replaces.
            $errors = [];

            foreach ($exception->errors() as $key => $messages) {
                $errors[str_starts_with($key, 'arguments') ? $field . substr($key, strlen('arguments')) : $key] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }
    }

    /** @return Builder<Model> */
    private function readPageQuery(Context $context, stdClass $wire): Builder
    {
        /** @var array<string, mixed> $state */
        $state = json_decode(json_encode($wire, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $context = $context->forComponent($this)->withArguments($state);
        // Query builder rules need the table's original JSON shapes.
        $context->wireRequest = (object) ['arguments' => $wire];
        [$filters, , , , , , $activeTab] = $this->selectionInput($context, $state);

        try {
            [$query, $selection] = $this->resolveQuery($context, $filters, sort: null, direction: 'asc', page: 1, perPage: null, arguments: $state, tab: $this->tabs[$activeTab] ?? null);

            if ($query === null) {
                throw new LogicException('Page table queries require a model-backed table.');
            }

            $this->applyListFilters($query, $selection, true);
        } catch (InvalidSelection $exception) {
            throw ValidationException::withMessages(['arguments.' . $exception->field => $exception->getMessage()]);
        }

        return $query;
    }

    /** @return array{?\Filament\Resources\Resource, RecordList, Table, RecordList, (Closure(bool): Builder<Model>) | null} */
    private function prepareTableQuery(Context $context, mixed $source, ?ListTab $tab, ?PaginationMode $mode = null): array
    {
        $list = $this->resolveList();
        $listName = $tab === null ? $this->listName : $tab->getList();

        if ($source instanceof Resource) {
            $source->authorizeViewAny();

            if ($this->standaloneList !== null) {
                throw new LogicException('Define the list on the resource.');
            }

            [$registeredTable, $registeredList] = $source->resolveTableList($listName);

            if ($source->getSource() !== null) {
                if ($registeredTable->query !== null || $registeredTable->records !== null || $registeredTable->standaloneList !== null) {
                    throw new LogicException('A resource owns its table data source.');
                }

                if ($registeredTable->defaults !== null) {
                    $registeredList = $registeredTable->defaults->forSource($registeredList);
                }

                return [$source, $list->forSource($registeredList), $registeredTable, $registeredList, null];
            }

            $list = $list->withDefaults($registeredList);
            $mode ??= $list->getPaginationMode();

            return [$source, $list->paginationMode($mode), $registeredTable, $registeredList, $source->prepareListQuery($registeredList, $mode, $tab?->getModifyQueryUsing())];
        }

        if (! $source instanceof Builder) {
            throw new LogicException('A table query must return an Eloquent builder.');
        }

        if ($tab?->getList() !== null) {
            throw new LogicException('Named lists require a resource table.');
        }

        $mode ??= $list->getPaginationMode();
        $list->paginationMode($mode);

        if (($modify = $tab?->getModifyQueryUsing()) !== null) {
            $list->modifyQueryUsing($modify);
        }

        $getQuery = function (bool $withTrashed) use ($context, $source, $list, $mode): Builder {
            $query = $this->modelQuery($source, $mode, $withTrashed);
            // Apply ownership outside the source's grouped conditions, including raw `OR` clauses.
            $context->scopeToTenant($query);

            foreach ($list->resolveQueryModifiers() as $modify) {
                $base ??= clone $query;
                $scope = clone $base;
                $result = $context->evaluate($modify, $this, ['query' => $scope]);

                if ($result !== null && $result !== $scope) {
                    throw new LogicException('Modify the supplied table query instead of replacing it.');
                }

                $this->restrictQuery($query, $scope, $mode);
            }

            return $query;
        };

        return [null, $list, $this, $list, $getQuery];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<array-key, mixed>  $arguments
     * @return array{?Builder<Model>, ListSelection, ?\Filament\Resources\Resource, RecordList, Table, array<string, Attribute>, array<string, array{string, string, string, ?Closure} | null>, RecordList}
     */
    private function resolveQuery(Context $context, array $filters, ?string $sort, string $direction, int $page, ?int $perPage, array $arguments, ?ListTab $tab, ?TableReordering $reordering = null): array
    {
        $source = $reordering->source ?? $context->evaluate($this->query, $this);
        [$resource, $list, $registeredTable, $registeredList, $getQuery] = $this->prepareTableQuery($context, $source, $tab);

        if ($getQuery === null) {
            assert($resource instanceof Resource);
            $selection = $this->resolveSourceSelection($resource, $list, $context, $filters, $sort, $direction, $page, $perPage, $arguments);

            return [null, $selection, $resource, $registeredList, $registeredTable, $this->getBoundAttributes(), [], $list];
        }

        $prepared = $this->prepareFilters($list, $context, $filters, $arguments);
        $context->request->attributes->set($this->trashedFilterStateKey(), $prepared->trashed);
        $query = $getQuery($prepared->withTrashed);
        $model = $query->getModel();

        if ($this->pickerQuery !== null && $this->query !== $this->pickerQuery) {
            if ($model::class !== $this->pickerQuery->getModel()::class || $query->getConnection() !== $this->pickerQuery->getConnection()) {
                throw new LogicException('The table and relationship must use the same model and connection.');
            }
            $this->restrictQuery($query, $this->pickerQuery->applyScopes(), $list->getPaginationMode());
        }

        $duplicates = $this->allowsDuplicates($context);
        $this->restrictTableQuery($query, $context, $resource, $list->getPaginationMode(), $duplicates);
        $bound = $this->getBoundAttributes();
        $requested = $this->withQueryColumns($bound, $list->getSortQueries(), $prepared->definitions);
        [$readable, $related, $aggregates, $declared] = $this->queryColumns($context, $query, $requested, $resource, $registeredTable, $registeredList);
        $attributes = array_intersect_key($bound, $readable);

        if (($only = $list->getOnly()) !== null) {
            $attributes = array_intersect_key($attributes, array_flip($only));
        }

        $selection = $list->select(
            $attributes,
            $prepared,
            $sort,
            $direction,
            $page,
            $perPage,
            table: $this,
            tableContext: $context,
            model: $model,
            declared: $declared,
            grouping: $this->groupingInput($arguments, 'grouping'),
            groupingDirection: $this->groupingInput($arguments, 'groupingDirection'),
            groupAttributes: function (array $requested) use ($model, $resource, $bound): array {
                foreach ($requested as $name => $attribute) {
                    $column = $this->getColumns()[$name] ?? null;

                    if ($column?->hasAggregate() || $column?->canViewAttribute() === false) {
                        unset($requested[$name]);
                    }
                }

                return $this->groupingAttributes($model, $resource, array_intersect_key($bound, $requested) + $requested);
            },
            related: $related,
        );

        if ($selection->grouping !== null) {
            $column = $selection->grouping->getColumn();
            $case = ($this->getColumns()[$column] ?? null)?->getAttributeCase();

            if ($case !== null && $case !== $selection->groupingInputs[$column]->getAttributeCase()) {
                $selection->columnViewRules[$column] = Attribute::make($column)->attributeCase($case);
            }
        }

        $searchable = array_diff_key($readable, array_diff_key($bound, $selection->attributes));
        $selection->search = $this->resolveSearch($context, $selection, $searchable, $arguments);
        $selection->search->related = $related;

        $selection->hasDuplicateLinks = $duplicates;

        return [$query, $selection, $resource, $registeredList, $registeredTable, $bound, $aggregates, $list];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<array-key, mixed>  $arguments
     */
    private function resolveSourceSelection(Resource $resource, RecordList $list, Context $context, array $filters, ?string $sort, string $direction, int $page, ?int $perPage, array $arguments): ListSelection
    {
        if ($this->reorderColumn !== null || $this->hasBulkActions($context->getChildComponents(), $context) || $this->hasBulkActions($this->getRecordActions())) {
            throw new LogicException('Bulk actions and reordering require a model-backed resource table.');
        }

        foreach ($this->tabs as $tab) {
            if ($tab->getModifyQueryUsing() !== null || $tab->hasBadge($context)) {
                throw new LogicException('List tab queries and badges require a model-backed resource table.');
            }
        }

        if ($this->searchUsing !== null || $this->extraSearchableColumns !== []) {
            throw new LogicException('Define source searches on the record list.');
        }

        if (($arguments['reordering'] ?? false) === true || array_intersect_key($arguments, array_flip(['selection', 'select', 'deselect', 'selectAll']))) {
            throw new InvalidSelection('selection');
        }

        $declared = [];
        $attributes = $resource->declaredAttributes($list->getSourceOnly(), $declared);

        foreach ($this->getColumns() ?? [] as $name => $column) {
            if ($column->readsRelationship() || $column->hasAggregate() || $column->getSortQuery() !== null || $column->getSearchQuery() !== null) {
                throw new LogicException('Relationship columns, aggregates and column queries require a model-backed resource table.');
            }

            if (isset($attributes[$name]) && $column->getAttributeCase() !== $attributes[$name]->getAttributeCase() && ! $column->canViewAttribute()) {
                unset($attributes[$name]);
            }
        }

        $selection = $list->select(
            $attributes,
            $this->prepareFilters($list, $context, $filters, $arguments),
            $sort,
            $direction,
            $page,
            $perPage,
            table: $this,
            tableContext: $context,
            declared: $declared,
            grouping: $this->groupingInput($arguments, 'grouping'),
            groupingDirection: $this->groupingInput($arguments, 'groupingDirection'),
        );

        // A source can search attributes that have no column. Individual inputs need a visible binding.
        $available = array_diff_key($selection->attributes, $selection->hiddenColumns);
        $search = $list->resolveSearch($available);
        $search->individual = array_intersect_key($search->individual, $this->getBoundAttributes());
        $search->enabled = $search->enabled && $this->isSearchable !== false;

        foreach (array_intersect_key($this->getColumns() ?? [], $available) as $name => $column) {
            if ($column->hasSortSetting() && ! in_array($name, $selection->sorts, true) && $column->allowsCustomSort($this)) {
                throw new LogicException("The data source does not support sorting by [{$name}].");
            }

            if ($column->isGloballySearchable($context) && array_any($column->getSearchColumns(), static fn (string $target): bool => ! in_array($target, $search->global, true))) {
                throw new LogicException("The data source does not support searching [{$name}].");
            }

            if ($column->isIndividuallySearchable($context) && ($column->getSearchColumns() !== ($search->individual[$name] ?? null))) {
                throw new LogicException("The data source does not support individual search for [{$name}].");
            }
        }

        $selection->search = $search->resolve($arguments['search'] ?? null, $arguments['columnSearches'] ?? []);

        return $selection;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<string, Attribute>  $requested
     * @return array{array<string, Attribute>, array<string, Closure(bool=, ?string=): Builder<Model>>, array<string, array{string, string, string, ?Closure} | null>, array<string, true>}
     */
    private function queryColumns(Context $context, Builder $query, array $requested, ?Resource $resource, self $registeredTable, RecordList $registeredList): array
    {
        $model = $query->getModel();
        $columns = $this->getColumns() ?? [];
        $aggregates = [];

        foreach (array_intersect_key($columns, $requested) as $name => $column) {
            if ($column->hasAggregate()) {
                $aggregates[$name] = $column->getAggregate($context);
            }
        }

        $declared = [];
        $pivotColumns = array_filter($columns, static fn (Column $column): bool => $column->isPivotAttribute());
        $requested = array_diff_key($requested, $pivotColumns);
        $readable = $resource?->readableTableAttributes($model, $registeredTable, $registeredList, $requested, $aggregates, $declared) ?? $this->visibleAttributes($model, $requested);
        $related = [];

        foreach ($readable as $name => $attribute) {
            if (array_key_exists($name, $aggregates)) {
                $target = $aggregates[$name];
            } elseif (str_contains($name, '.')) {
                [$relationship, $field] = explode('.', $name, 2);
                $target = [null, $relationship, $field, null];
            } else {
                continue;
            }

            $relationships ??= $resource?->getRelationships();
            $column = $columns[$name] ?? null;

            if ($target === null || ($relationships !== null && ! in_array($target[1], $relationships, true)) || ! $this->canReadRelatedValue($query, $target, $resource)
                || $attribute->getAttributeCase()?->getAttribute()->hasViewAuthorizationCallback() || ! $attribute->canViewAttribute()
                || $column?->getAttributeCase()?->getAttribute()->hasViewAuthorizationCallback() || $column?->canViewAttribute() === false) {
                unset($readable[$name]);

                continue;
            }

            $related[$name] = function (bool $sort = false, ?string $operation = null) use ($query, $target, $resource): Builder {
                // A time-dependent constraint must select the same rows for search, order and display.
                static $aggregate;

                if ($target[0] === null) {
                    // A query builder rule can aggregate a related attribute when the caller may read its aggregates.
                    if ($operation !== null) {
                        $target[0] = $operation;

                        return $this->canReadRelatedValue($query, $target, $resource) ? $this->relatedQuery($query, $target) : throw new InvalidSelection('filters');
                    }

                    return $this->relatedQuery($query, $target, $sort);
                }

                if (! $aggregate instanceof Builder) {
                    $aggregate = $this->relatedQuery($query, $target);
                }

                return clone $aggregate;
            };
        }

        // Access to a pivot value depends on the owner, so it's the same for every row. A hidden column can't be read, sorted or searched.
        foreach ($pivotColumns as $name => $column) {
            if (! $this->canViewPivotColumn($column)) {
                continue;
            }

            $readable[$name] = Attribute::make($name);
            $related[$name] = fn (bool $sort = false): Builder => $this->pivotValueQuery($context, $query, Str::after($name, 'pivot.'));
        }

        return [$readable, $related, $aggregates, $declared];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<array-key, mixed>  $arguments
     * @return array{list<Record>, array<string, mixed>, ListSelection, array<array-key, Model | Record>, ?\Filament\Resources\Resource, ?Builder<Model>, ?ColumnManager}
     */
    private function loadRecords(Context $context, array $filters, ?string $sort, string $direction, int $page, ?int $perPage, bool $opening, ?string $cursor, ?string $activeTab, bool $withSubjects, array $arguments, bool $rendering, bool $controlsOnly = false, ?TableReordering $reordering = null): array
    {
        $tab = $this->tabs[$activeTab] ?? null;
        $listName = $tab === null ? $this->listName : $tab->getList();
        $scope = ['table', request()->path(), $this->resourceSlug, $listName, $context->getComponentDefinitionPath(), $context->getContainer(), $activeTab];

        if ($reordering) {
            $arguments['grouping'] = '';
            unset($arguments['groupingDirection']);
        }

        if ($this->query !== null) {
            [$query, $selection, $resource, $registeredList, $registeredTable, $bound, $resolvedAggregates, $list] = $this->resolveQuery($context, $filters, $sort, $direction, $page, $perPage, $arguments, $tab, $reordering);
            $manager = $rendering ? app(ColumnManager::class, ['context' => $context, 'selection' => $selection, 'arguments' => $arguments, 'table' => $this]) : null;

            if ($controlsOnly) {
                if ($this->pickerLabels !== null) {
                    return [[], [], $selection, [], $resource, $query, $manager];
                }

                return [[], [], $selection, [], null, null, $manager];
            }

            if ($query === null) {
                assert($resource instanceof Resource);
                // Source controls can use list attributes that are not table columns.
                $available = $selection->attributes;
                $selection->attributes = array_intersect_key($available, $bound);
                $inputs = clone $selection;

                foreach ($manager->visible ?? [] as $name => $column) {
                    foreach ($column->getRequiredAttributes($context) ?? [] as $path) {
                        if (isset($available[$path])) {
                            $selection->columnInputs[$name][$path] = true;
                            $inputs->attributes[$path] = $available[$path];
                        }
                    }
                }

                $subjects = [];
                $linked = $this->linkedRecordKey($opening, $reordering, $arguments);
                $results = $resource->paginateSource($inputs, $listName, $linked === null ? $page : 1, $linked === null ? $cursor : null, $scope, $subjects, $linked);

                return [array_values($results->items()), ListSelection::pagination($results), $selection, $subjects, $resource, null, $manager];
            }

            $model = $query->getModel();
            $inputs = clone $selection;

            if ($manager !== null) {
                $needed = $manager->visible;
                $needsBoundAttributes = $this->hasColumnsLayout() || $this->stylesRecordsByRecord();
                $requested = [];
                $aggregates = [];

                foreach ($manager->visible as $name => $column) {
                    $needsBoundAttributes = $needsBoundAttributes || $column->needsBoundAttributes();
                    $paths = $column->getRequiredAttributes($context) ?? [];

                    if (($column->readsRelationship() || $column->hasAggregate()) && ! $column->isPivotAttribute()) {
                        $paths[] = $name;
                    }

                    foreach ($paths as $path) {
                        $selection->columnInputs[$name][$path] = true;

                        if (isset($bound[$path])) {
                            $needed[$path] = $bound[$path];
                        } else {
                            $requested[$path] ??= Attribute::make($path)->attributeCase(($this->tableColumns[$path] ?? null)?->getAttributeCase());
                        }
                    }
                }

                if (! $needsBoundAttributes) {
                    $inputs->attributes = array_intersect_key($inputs->attributes, $needed);
                }

                foreach (array_intersect_key($this->getColumns() ?? [], $requested) as $name => $column) {
                    if (! $column->hasAggregate()) {
                        continue;
                    }

                    $aggregate = array_key_exists($name, $resolvedAggregates) ? $resolvedAggregates[$name] : $column->getAggregate($context);

                    if ($aggregate === null) {
                        unset($requested[$name]);
                    } else {
                        $aggregates[$name] = $aggregate;
                    }
                }

                if ($requested) {
                    $requested = $this->viewableAttributes($requested);
                    $readable = $resource !== null
                        ? $resource->readableTableAttributes($model, $registeredTable, $registeredList, $requested, $aggregates)
                        : $this->visibleAttributes($model, $requested);
                    $inputs->attributes += $this->viewableAttributes($readable);
                    $inputs->aggregates = array_intersect_key($aggregates, $inputs->attributes);

                    foreach (array_intersect_key($requested, $inputs->attributes) as $name => $attribute) {
                        if ($attribute->getAttributeCase() !== null && $attribute->getAttributeCase() !== $inputs->attributes[$name]->getAttributeCase()) {
                            $inputs->columnViewRules[$name] = $attribute;
                        }
                    }
                }
            }

            $relationships = null;

            foreach ($inputs->attributes as $name => $attribute) {
                $relationship = $inputs->aggregates[$name][1] ?? (str_contains($name, '.') ? strrchr($name, '.', true) : null);

                if ($relationship === null) {
                    continue;
                }

                $relationships ??= $resource?->getRelationships();

                if (($relationships !== null && ! in_array($relationship, $relationships, true)) || (isset($inputs->aggregates[$name]) && ! $this->canReadRelatedValue($query, $inputs->aggregates[$name], $resource))) {
                    unset($inputs->attributes[$name], $inputs->aggregates[$name]);
                }
            }

            // A visible pivot column reads its row's link through an aliased subquery.
            foreach ($manager->visible ?? [] as $name => $column) {
                if ($column->isPivotAttribute() && isset($selection->search->related[$name])) {
                    $selection->columnInputs[$name][$name] = true;
                    $inputs->attributes[$name] = Attribute::make($name);
                    $inputs->pivotColumns[$name] = true;
                }
            }

            if ($reordering) {
                $inputs->sort = $reordering->column;
                $inputs->sortQuery = null;
                $inputs->direction = $reordering->direction;

                if ($inputs->paginationMode === PaginationMode::Cursor) {
                    $inputs->paginationMode = PaginationMode::Simple;
                }
            }
            $position = ($this->pickerLabels !== null ? $selection : $inputs)->resolveCursor([$query->getModel()::class, ...$scope], $page, $cursor);
            // Existing choices may be outside the displayed filters or search.
            $source = $this->pickerLabels !== null ? clone $query : null;
            $this->applyListFilters($query, $inputs, true);

            if ($this->pickerLabels !== null) {
                $candidates = clone $query;
                $this->applyListOrder($candidates, $inputs, $inputs->direction);
                $batches = $candidates->lazy(100)->chunk(100)->map(static fn ($batch) => $batch->keyBy($model->getKeyName())->all());
                [$eligible, $pagination] = $this->pickerPage($context, $batches, $selection, $page, $position, $resource);
                $query->whereKey(array_keys($eligible));
                $inputs->paginationMode = PaginationMode::Simple;
                $page = 1;
                $position = null;
            }

            if ($source === null && ($reordering?->saving || (! $opening && $this->hasBulkActions($context->getChildComponents(), $context)))) {
                $source = clone $query;
            }

            if (($inputs->paginationMode === PaginationMode::Cursor) && $this->isGroupsOnly($context)) {
                throw new LogicException('Groups-only tables need numbered or simple pagination.');
            }

            // Pickers list choices, so they have no summaries.
            $summaries = ($manager === null) || $reordering || ($this->pickerLabels !== null) ? null : $this->prepareSummaries($list, $query, $inputs, $resource, $manager->visible);
            $lookahead = $summaries?->canSummarizeGroups() ? clone $query : null;

            if ($reordering?->saving) {
                $query->lockForUpdate();
            } elseif ($rendering && $resource === null && $this->reorderColumn !== null && $source === null) {
                $source = $query;
            }
            $models = [];

            if ($withSubjects || $manager?->hasEditableColumns || $reordering || $selection->hasDuplicateLinks) {
                // Keep the full models server-side before pagination projects them into display records.
                if ($query->getQuery()->columns === null) {
                    $query->select($query->qualifyColumn('*'));
                }

                $query->afterQuery(static function (iterable $items) use (&$models, $selection): void {
                    foreach ($items as $item) {
                        if (! $item instanceof Model) {
                            continue;
                        }

                        $key = self::modelKey($item, $selection->hasDuplicateLinks);
                        $models[$key] = $item;

                        if ($selection->hasDuplicateLinks) {
                            $selection->relatedKeys[$key] = self::modelKey($item);
                        }
                    }
                });
            }

            if ($reordering && ! $reordering->paginated) {
                $this->applyListOrder($query, $inputs, $inputs->direction);
                $aliases = $this->selectDisplayAttributes($query, $inputs, $inputs->search->related ?? []);
                $rows = array_map(fn (Model $model): Record => $this->toRecord($model, $inputs->attributes, $aliases), $query->get()->all());

                return [array_values($rows), ['page' => 1, 'perPage' => $selection->perPage, 'total' => count($rows)], $selection, $models, $resource, $source, $manager];
            }

            if (($linked = $this->linkedRecordKey($opening, $reordering, $arguments)) !== null) {
                if ($selection->hasDuplicateLinks) {
                    $query->where('filament_links.filament_link_key', $linked);
                } else {
                    $query->whereKey($linked);
                }
                [$page, $position] = [1, null];
                // A linked record is one row, so it has no summaries.
                $summaries = null;
            }

            if (($summaries !== null) && ($lookahead !== null) && $this->isGroupsOnly($context)) {
                [$selection->summaries, $pagination] = $this->summarizeGroupsOnly($summaries, $list, $lookahead, $inputs, $page);

                return [[], $pagination, $selection, [], $resource, $source, $manager];
            }

            $results = $this->paginateFilteredQuery($query, $inputs, $page, $position);
            $rows = array_values($results->items());
            $pagination ??= ListSelection::pagination($results);

            if ($summaries !== null) {
                $selection->summaries = $this->summarizeRecords($summaries, $list, $inputs, $rows, $pagination, $lookahead);
            }

            return [$rows, $pagination, $selection, $models, $resource, $source, $manager];
        }

        $list = $this->resolveList();

        if (! $this->isPaginated) {
            if ($page !== 1) {
                throw new InvalidSelection('page');
            }
            $list->paginated([10])->paginationMode(PaginationMode::Default);
        }

        $selection = $list->select(
            $this->getBoundAttributes(),
            $this->prepareFilters($list, $context, $filters, $arguments),
            $sort,
            $direction,
            $page,
            $perPage,
            $list->getOnly(),
            table: $this,
            tableContext: $context,
            grouping: $this->groupingInput($arguments, 'grouping'),
            groupingDirection: $this->groupingInput($arguments, 'groupingDirection'),
            groupAttributes: fn (array $requested): array => $this->viewableAttributes(array_intersect_key($this->getBoundAttributes(), $requested) + $requested),
        );
        $selection->search = $this->resolveSearch($context, $selection, [], $arguments);
        $manager = $rendering ? app(ColumnManager::class, ['context' => $context, 'selection' => $selection, 'arguments' => $arguments, 'table' => $this]) : null;

        if ($controlsOnly) {
            return [[], [], $selection, [], null, null, $manager];
        }

        if ($this->isGroupsOnly($context)) {
            throw new LogicException('Groups-only tables summarize groups in the database, so they need a query instead of `records()`.');
        }

        $paginated = $reordering->paginated ?? $this->isPaginated;

        if ($reordering) {
            $selection->sort = $reordering->column;
            $selection->direction = $reordering->direction;

            if ($selection->paginationMode === PaginationMode::Cursor) {
                $selection->paginationMode = PaginationMode::Simple;
            }
        }
        $position = $selection->resolveCursor($scope, $page, $cursor);

        if ($this->pickerLabels !== null) {
            $batches = $this->customPickerBatches($context, $selection);
            [$results, $pagination] = $this->pickerPage($context, $batches, $selection, $page, $position, paginated: $paginated);
        } else {
            $results = $this->loadCustomRecords($context, $selection, $position?->encode() ?? $page, $paginated, $reordering !== null);
        }

        if ($reordering && $results instanceof Paginator && ($results->currentPage() !== $page || $results->perPage() !== $selection->perPage)) {
            abort(409);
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

            $group = null;

            if ($selection->grouping !== null) {
                $visible = array_filter($selection->groupingInputs, fn (Attribute $attribute): bool => $attribute->canViewAttribute(
                    ($this->getColumns()[$attribute->getName()] ?? null) instanceof EditableColumn
                        ? app(Record::class, ['key' => $key, 'attributes' => $values])
                        : $values,
                ));
                $group = $selection->describeGroup($key, array_intersect_key($values, $visible));
            }

            $rows[] = app(Record::class, ['key' => $key, 'attributes' => $values, 'group' => $group]);
        }

        $pagination ??= $paginated ? $selection->customPagination($results) : ['page' => 1, 'perPage' => $selection->perPage, 'total' => count($rows)];

        // Pickers list choices, so they have no summaries.
        if (($manager !== null) && ! $reordering && ($this->pickerLabels === null)) {
            $selection->summaries = $this->summarizeCustomRecords($list, $selection, $rows, $pagination, $this->customRecordParameters($selection, $position?->encode() ?? $page, $paginated), $manager->visible);
        }

        return [$rows, $pagination, $selection, [], null, null, $manager];
    }

    /** @return iterable<mixed, mixed> */
    private function loadCustomRecords(Context $context, ListSelection $selection, int | string $page, bool $paginated, bool $reordering = false, bool $unfiltered = false): iterable
    {
        $results = $context->evaluate($this->records, $this, $this->customRecordParameters($selection, $page, $paginated, $reordering, $unfiltered));

        if ($paginated !== ($results instanceof Paginator || $results instanceof CursorPaginator) || ! is_iterable($results)) {
            throw new LogicException('Return a keyed paginator for a paginated table or keyed records otherwise.');
        }

        return $results;
    }

    /**
     * The arguments of a `records()` callback, which also reach custom summaries.
     *
     * @return array<string, mixed>
     */
    private function customRecordParameters(ListSelection $selection, int | string $page, bool $paginated, bool $reordering = false, bool $unfiltered = false): array
    {
        $search = $selection->search;
        assert($search !== null);

        return [
            'isReordering' => $reordering,
            'isPaginated' => $paginated,
            'filters' => $unfiltered ? [] : $selection->describedValues(),
            'search' => $unfiltered ? null : $search->search,
            'columnSearches' => $unfiltered ? [] : $search->columnSearches,
            'searchWords' => $unfiltered ? [] : $search->searchWords,
            'columnSearchWords' => $unfiltered ? [] : $search->columnSearchWords,
            'searchColumns' => array_values(array_filter($search->global, is_string(...))),
            'sort' => [$selection->sort, $selection->direction],
            'sortColumn' => $selection->sort,
            'sortDirection' => $selection->direction,
            'grouping' => $selection->grouping?->getId(),
            'groupingDirection' => $selection->groupingDirection,
            'page' => $page,
            'paginationMode' => $selection->paginationMode,
            'recordsPerPage' => $selection->perPage,
        ];
    }

    /** @return iterable<array<array-key, mixed>> */
    private function customPickerBatches(Context $context, ListSelection $selection, bool $unfiltered = false): iterable
    {
        $page = 1;

        do {
            $results = $this->loadCustomRecords($context, $selection, $page, $this->isPaginated, unfiltered: $unfiltered);

            if (! $results instanceof Paginator && ! $results instanceof CursorPaginator) {
                yield is_array($results) ? $results : iterator_to_array($results);

                return;
            }

            if ($results instanceof Paginator && $results->currentPage() !== $page) {
                throw new InvalidSelection('page');
            }

            if (! $unfiltered) {
                $selection->customPagination($results);
            }
            yield $results->items();

            if (! $results->hasMorePages()) {
                return;
            }

            $next = $results instanceof CursorPaginator ? $results->nextCursor()?->encode() : $results->currentPage() + 1;

            if ($next === null || $next === $page) {
                throw new InvalidSelection('cursor');
            }
            $page = $next;
        } while (true);
    }

    private function isCustomRecordSelectable(Context $context, string | int $key, mixed $attributes): bool
    {
        return is_array($attributes) && ($this->checkIfRecordIsSelectableUsing === null || $context->evaluate($this->checkIfRecordIsSelectableUsing, $this, [
            'record' => app(Record::class, ['key' => $key, 'attributes' => $attributes]),
        ]));
    }

    /**
     * Option policies can reject individual matches, so count only eligible records and retain just the requested page.
     *
     * @template T
     *
     * @param  iterable<array<array-key, T>>  $batches
     * @return array{array<array-key, T>, array<string, mixed>}
     */
    private function pickerPage(Context $context, iterable $batches, ListSelection $list, int $page, ?Cursor $position, ?Resource $resource = null, bool $paginated = true): array
    {
        $labels = $this->pickerLabels;
        assert($labels !== null);
        $selectable = $this->selectableRecord($context, $list);
        $offset = $position?->toArray()['offset'] ?? (($page - 1) * $list->perPage);

        if (! is_int($offset) || $offset < 0) {
            throw new InvalidSelection('cursor');
        }

        $rows = [];
        $total = 0;

        foreach ($batches as $batch) {
            $eligible = $labels(array_map(strval(...), array_keys($batch)));

            foreach (array_intersect_key($batch, $eligible) as $key => $record) {
                if ($record instanceof Model && (($resource && ! $resource->canView($record)) || ! $selectable($record))) {
                    continue;
                }

                if (! $record instanceof Model && ! $this->isCustomRecordSelectable($context, $key, $record)) {
                    continue;
                }

                if ($total++ < $offset) {
                    continue;
                }

                if (! $paginated || count($rows) < $list->perPage) {
                    $rows[$key] = $record;
                } elseif ($list->paginationMode !== PaginationMode::Default) {
                    break 2;
                }
            }
        }

        $more = $total > $offset + $list->perPage;
        $pagination = match ($list->paginationMode) {
            PaginationMode::Default => ['page' => $page, 'total' => $total],
            PaginationMode::Simple => ['page' => $page, 'hasMore' => $more],
            PaginationMode::Cursor => [
                'previousCursor' => $offset ? $list->protectCursor(new Cursor(['offset' => $offset - $list->perPage], false))->encode() : null,
                'nextCursor' => $more ? $list->protectCursor(new Cursor(['offset' => $offset + $list->perPage]))->encode() : null,
            ],
        };

        return [$rows, ['perPage' => $list->perPage, ...$pagination]];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<array-key, mixed>  $arguments
     */
    private function prepareFilters(RecordList $list, Context $context, array $filters, array $arguments): ListFilters
    {
        $reset = $arguments['resetFilters'] ?? [];

        if (! is_array($reset) || ! array_is_list($reset) || array_filter($reset, is_string(...)) !== $reset) {
            throw new InvalidSelection('resetFilters');
        }

        foreach ($reset as $name) {
            unset($filters[$name]);
        }

        return $list->prepareFilters($filters, $context, array_key_exists('filters', $arguments) ? $reset : true);
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function renderFiltersTriggerAction(Context $context, ?Closure $modify = null): array
    {
        $action = $this->getFiltersTriggerAction($context);
        $action = $context->evaluate($modify, $this, ['action' => $action, 'table' => $this]) ?? $action;

        if (! $action instanceof Action) {
            throw new LogicException('Return the filters trigger action or nothing.');
        }

        return $action->renderStandaloneTrigger($context);
    }

    /** @return array<string, mixed> */
    private function renderFilters(Context $context, ListSelection $selection): array
    {
        $layout = $this->getFiltersLayout($context);
        $columns = $this->getFiltersFormColumns($context);

        if (is_array($columns)) {
            $columns = array_filter($columns, static fn ($count): bool => $count !== null) ?: 1;
        }
        $columns = $columns === null ? [] : Columns::merge([], $columns);
        $hiddenIndicators = $context->evaluate($this->areFilterIndicatorsHidden, $this, ['table' => $this]);
        $fields = [];
        $selected = [];
        $indicators = [];
        $indicatorCounts = [];
        $trigger = $this->filtersTriggerAction !== null && $selection->filters !== [] ? $this->renderFiltersTriggerAction($context) : null;

        foreach ($selection->filters as $name => $filter) {
            if ($filter instanceof QueryFilter) {
                $value = $selection->values[$name] ?? null;

                if ($value !== null) {
                    $items = $filter->getIndicators(is_array($value) ? $value : ['isActive' => $value]);

                    if ($hiddenIndicators || ($items === [])) {
                        $indicatorCounts[$name] = count($items);
                    }

                    foreach ($hiddenIndicators ? [] : $items as $indicator) {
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

            if ($filter instanceof SelectFilter && isset($selection->values[$name])) {
                $selected[$name] = $selection->values[$name];
            }

            $fields[] = match (true) {
                $filter instanceof QueryFilter, $filter instanceof SelectFilter, $filter instanceof TernaryFilter => $filter->getFormField(),
                $filter instanceof TextFilter => TextInput::make($filter->getName())->label($filter->getLabel()),
                default => TextInput::make($filter->getName()),
            };
        }

        // Selects label chosen options from their state, including records outside the options they loaded.
        $form = Form::make('filters')->submitAction(false)->fillUsing(static fn (): array => $selected)->schema($fields);

        return [
            'filters' => $fields === [] ? [] : $form->render($context->forSurface(), 'filters')['schema'],
            ...$layout === FiltersLayout::Dropdown ? [] : ['filtersLayout' => $layout->value],
            ...$columns === [] ? [] : ['filtersFormColumns' => $columns],
            ...$trigger === null ? [] : ['filtersTriggerAction' => $trigger],
            ...$this->hasDeferredFilters($context) ? [] : ['deferredFilters' => false],
            ...$hiddenIndicators ? ['hiddenFilterIndicators' => true] : [],
            'appliedFilters' => (object) $selection->appliedFilters,
            ...$selection->filterDrafts === [] ? [] : ['filterDrafts' => (object) $selection->filterDrafts],
            ...$selection->filterForms === [] ? [] : ['filterForms' => (object) $selection->filterForms],
            ...$indicatorCounts === [] ? [] : ['filterIndicatorCounts' => (object) $indicatorCounts],
            ...$indicators === [] ? [] : ['filterIndicators' => $indicators],
        ];
    }
}

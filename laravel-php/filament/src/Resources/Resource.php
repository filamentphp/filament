<?php

namespace Filament\Resources;

use Closure;
use Filament\Actions\Concerns\HasActions;
use Filament\Context;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use ReflectionMethod;
use ReflectionProperty;
use stdClass;
use WeakMap;

class Resource
{
    use Concerns\EvaluatesResourceCallbacks;
    use Concerns\HasApi;
    use HasActions;

    /** @var class-string<Model> | null */
    protected ?string $model = null;

    protected ?string $slug = null;

    private ?string $registeredSlug = null;

    /** @var list<Closure> */
    protected array $queryModifiers = [];

    protected ?Closure $authorizeResourceUsing = null;

    protected ?Closure $authorizeRecordUsing = null;

    /** @var list<Attribute | AttributeGroup> | Closure | null */
    protected array | Closure | null $attributes = null;

    protected ?Table $table = null;

    private ?Table $readingTable = null;

    protected ?RecordList $list;

    /** @var array<string, RecordList> */
    protected array $lists = [];

    /** @param class-string<Model> | null $model */
    public function __construct(?string $model = null)
    {
        $this->model = $model ?? $this->model;
        $this->list = RecordList::make();
    }

    /** @param class-string<Model> | null $model */
    public static function make(?string $model = null): static
    {
        return app(static::class, $model === null ? [] : ['model' => $model]);
    }

    /** @return class-string<Model> */
    public function getModel(): string
    {
        $model = $this->model ?? app()->getNamespace() . 'Models\\' . Str::beforeLast(class_basename(static::class), 'Resource');

        if (! is_subclass_of($model, Model::class)) {
            throw new LogicException("Resource model [{$model}] must be an Eloquent model.");
        }

        return $model;
    }

    public function slug(?string $slug): static
    {
        if ($this->registeredSlug !== null) {
            throw new LogicException('Set the resource slug before registering it on a panel.');
        }

        $this->slug = $slug;

        return $this;
    }

    public function getSlug(): string
    {
        return $this->slug ?? Str::kebab(Str::pluralStudly(class_basename($this->getModel())));
    }

    /** @internal */
    final public function lockSlug(string $slug): void
    {
        if (($this->registeredSlug !== null) && ($this->registeredSlug !== $slug)) {
            throw new LogicException('A registered resource must keep the same slug.');
        }

        $this->registeredSlug = $slug;
    }

    public function modifyQueryUsing(Closure $callback): static
    {
        $this->queryModifiers[] = $callback;

        return $this;
    }

    public function authorizeResourceUsing(Closure $callback): static
    {
        $this->authorizeResourceUsing = $callback;

        return $this;
    }

    public function authorizeRecordUsing(Closure $callback): static
    {
        $this->authorizeRecordUsing = $callback;

        return $this;
    }

    public function getViewAnyAuthorizationResponse(): Response
    {
        return $this->authorizationResponse('viewAny', $this->authorizeResourceUsing);
    }

    final public function canViewAny(): bool
    {
        return $this->getViewAnyAuthorizationResponse()->allowed();
    }

    final public function authorizeViewAny(): void
    {
        $this->getViewAnyAuthorizationResponse()->authorize();
    }

    public function getViewAuthorizationResponse(Model $record): Response
    {
        return $this->authorizationResponse('view', $this->authorizeRecordUsing, $record);
    }

    private function authorizationResponse(string $ability, ?Closure $callback, ?Model $record = null): Response
    {
        $user = Context::currentUser();
        $gate = Gate::forUser($user);
        $subject = $record ?? $this->getModel();
        $policy = $gate->getPolicyFor($subject);

        if (is_object($policy) && method_exists($policy, $ability)) {
            $response = $gate->inspect($ability, $subject);
        } else {
            // Honor `Gate::before()` without reporting a policy evaluation when the method is missing.
            try {
                $result = new ReflectionMethod($gate, 'callBeforeCallbacks')->invoke($gate, $user, $ability, [$subject]);
            } catch (AuthorizationException $exception) {
                return $exception->toResponse();
            }

            if (($result !== null) && (! $result)) {
                $denial = new ReflectionProperty($gate, 'defaultDenialResponse')->getValue($gate);

                return $denial instanceof Response ? $denial : Response::deny();
            }

            $response = $result instanceof Response ? $result : Response::allow();
        }

        if ($response->denied() || ($callback === null)) {
            return $response;
        }

        try {
            $result = $this->evaluate($callback, $record === null ? [] : ['record' => $record]);
        } catch (AuthorizationException $exception) {
            return $exception->toResponse();
        }

        if ($result instanceof Response) {
            return $result;
        }

        return $result === true ? $response : Response::deny();
    }

    final public function canView(Model $record): bool
    {
        return $this->getViewAuthorizationResponse($record)->allowed();
    }

    final public function authorizeView(Model $record): void
    {
        $this->getViewAuthorizationResponse($record)->authorize();
    }

    /** @param list<Attribute | AttributeGroup> | Closure $attributes */
    public function attributes(array | Closure $attributes): static
    {
        $this->attributes = $attributes;

        return $this;
    }

    /** @return list<Attribute | AttributeGroup> */
    public function getAttributes(): array
    {
        if ($this->attributes === null) {
            return array_values(($this->readingTable ?? $this->getTable())->getBoundAttributes());
        }

        $attributes = $this->attributes instanceof Closure
            ? $this->evaluate($this->attributes)
            : $this->attributes;

        if ((! is_array($attributes)) || (! array_is_list($attributes))) {
            throw new LogicException('Resource attributes must be a list of attributes or groups.');
        }

        foreach ($attributes as $attribute) {
            if ((! $attribute instanceof Attribute) && (! $attribute instanceof AttributeGroup)) {
                throw new LogicException('Expected a resource attribute or group.');
            }
        }

        return $attributes;
    }

    /**
     * @param  list<string> | null  $only
     * @return array<string, Attribute>
     */
    protected function getReadableAttributes(Model $model, ?array $only): array
    {
        $readable = [];
        $seen = [];

        foreach ($this->getAttributes() as $definition) {
            $allowed = (! $definition instanceof AttributeGroup) || $definition->isReadable();

            foreach ($definition instanceof AttributeGroup ? $definition->getAttributes() : [$definition] as $attribute) {
                $name = $attribute->getName();

                if (($name === '') || isset($seen[$name])) {
                    throw new LogicException("Invalid or duplicate resource attribute [{$name}].");
                }

                $seen[$name] = true;

                if ($allowed && (($only === null) || in_array($name, $only, true)) && $attribute->isReadable()) {
                    $readable[$name] = $attribute;
                }
            }
        }

        return $this->visibleAttributes($model, $readable);
    }

    public function table(?Table $table): static
    {
        $this->table = $table;

        return $this;
    }

    public function getTable(): Table
    {
        return $this->configureTable($this->table === null ? Table::make() : clone $this->table);
    }

    public function configureTable(Table $table): Table
    {
        return $table;
    }

    /** @internal */
    public function getTableForMount(Table $mount): Table
    {
        $attributes = request()->attributes;
        $tables = $attributes->get('filament.mountedTables');

        if (! $tables instanceof WeakMap) {
            $attributes->set('filament.mountedTables', $tables = new WeakMap);
        }

        $table = $tables[$mount] ?? null;

        return $table instanceof Table ? $table : ($tables[$mount] = $this->getTable());
    }

    public function list(?RecordList $list): static
    {
        $this->list = $list;

        return $this;
    }

    public function getList(): ?RecordList
    {
        if ($this->list === null) {
            return null;
        }

        $defaults = ($this->readingTable ?? $this->getTable())->getListDefaults();

        return $this->configureList($this->list->withDefaults($defaults, inferred: true));
    }

    public function configureList(RecordList $list): ?RecordList
    {
        return $list;
    }

    /** @param array<string, RecordList> $lists */
    public function lists(array $lists): static
    {
        if (array_key_exists('', $lists)) {
            throw new LogicException('Each named list needs a non-empty name.');
        }

        $this->lists = $lists;

        return $this;
    }

    /** @return array<string, RecordList> */
    public function getLists(): array
    {
        return $this->lists;
    }

    public function resolveList(?string $name = null): RecordList
    {
        $default = $this->getList();

        if ($name === null) {
            return $default ?? throw new InvalidArgumentException('This resource has no default list.');
        }

        if ($name === '') {
            throw new InvalidArgumentException('Unknown resource list.');
        }

        $list = $this->getLists()[$name] ?? throw new InvalidArgumentException('Unknown resource list.');

        return $default === null ? $list : $list->withDefaults($default);
    }

    /** @return Builder<Model> */
    protected function getEloquentQuery(): Builder
    {
        return $this->getModel()::query();
    }

    /** @return Builder<Model> */
    private function scopedQuery(?RecordList $list = null): Builder
    {
        $source = $this->getEloquentQuery()->applyScopes();
        $query = $source->getModel()->newModelQuery()->setEagerLoads($source->getEagerLoads());
        $this->restrictQuery($query, $source, keepSelections: true);

        foreach ([...$this->queryModifiers, ...($list?->resolveQueryModifiers() ?? [])] as $modify) {
            $scope = $query->getModel()->newModelQuery();
            $result = $this->evaluate($modify, ['query' => $scope]);

            if (($result !== null) && ($result !== $scope)) {
                throw new LogicException('Modify the supplied resource query instead of replacing it.');
            }

            $this->restrictQuery($query, $scope->applyScopes());
        }

        return $query;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  Builder<Model>  $scope
     */
    private function restrictQuery(Builder $query, Builder $scope, bool $keepSelections = false): void
    {
        $base = $scope->getQuery();
        $base->applyBeforeQueryCallbacks();

        if (isset($base->limit) || isset($base->offset) || isset($base->groupLimit) || isset($base->unions)) {
            throw new LogicException('Restrict resource records with query conditions, without limits, offsets or unions.');
        }

        if ($base->useWritePdo) {
            $query->useWritePdo();
        }

        $key = $query->getModel()->getQualifiedKeyName();
        $differentSource = $base->from !== $query->getQuery()->from;
        $keepSelections = $keepSelections && $base->columns;

        if (! ($differentSource || $base->joins || $base->groups || $base->havings || $query->getQuery()->joins)) {
            $query->getQuery()->addNestedWhereQuery($base);

            if ($keepSelections) {
                $columns = $query->qualifyColumn('*');
                $projections = array_filter($base->columns, static fn ($column): bool => ($column !== '*') && ($column !== $columns));
                $query->select([...$projections, $columns]);
                $query->getQuery()->setBindings($base->getRawBindings()['select'], 'select');
            }

            return;
        }

        // Keep joined columns and aggregates in the scope where they were selected.
        $selected = $base->clone()->reorder();

        if ((! $differentSource) && (! $keepSelections) && ! ($base->havings && $base->columns)) {
            $query->whereIn($key, $selected->select($key));

            return;
        }

        // The model's table name may refer to the outer query when the source has an alias.
        if ($differentSource) {
            $selected = $base->newQuery()->fromSub($selected, 'source_records')->select('source_records.*');
            $sourceKey = 'source_records.' . $query->getModel()->getKeyName();
        } else {
            $sourceKey = $key;
        }

        $selected->addSelect($sourceKey . ' as filament_resource_key');
        $records = $base->newQuery()->fromSub($selected, 'selected_records');

        if (! $keepSelections) {
            $query->whereIn($key, $records->select('selected_records.filament_resource_key'));

            return;
        }

        // Count each model once and let its original columns win for policies and accessors.
        if ($records->getGrammar() instanceof SqlServerGrammar) {
            // SQL Server rejects the trailing `order by` from `groupLimit()` inside a derived table.
            $records->select('selected_records.*')->selectRaw('row_number() over (partition by filament_resource_key order by filament_resource_key) as laravel_row');
            $query->where('resource_scope.laravel_row', 1);
        } else {
            $records->groupLimit(1, 'selected_records.filament_resource_key');
        }

        $query->joinSub($records, 'resource_scope', 'resource_scope.filament_resource_key', '=', $key)
            ->select(['resource_scope.*', $query->qualifyColumn('*')]);
        $query->getQuery()->afterQuery(self::removeScopeColumns(...));
    }

    /** @param Collection<int, stdClass> $records */
    private static function removeScopeColumns(Collection $records): void
    {
        foreach ($records as $record) {
            unset($record->filament_resource_key, $record->laravel_row);
        }
    }

    protected function resolveRecord(int | string $key): ?Model
    {
        $query = $this->scopedQuery();

        return $query->whereKey($key)->first([$query->qualifyColumn('*')]);
    }

    /** @internal */
    public function resolveActionRecord(int | string $key): Model
    {
        return $this->resolveRecord($key) ?? throw (new ModelNotFoundException)->setModel($this->getModel(), [$key]);
    }

    /** @param list<string> | null $only */
    public function find(int | string $key, ?array $only = null): ?Record
    {
        if (! $this->canViewAny()) {
            return null;
        }

        $record = $this->resolveRecord($key);

        if (($record === null) || (! $this->canView($record))) {
            return null;
        }

        return $this->toRecord($record, $this->getReadableAttributes($record, $only));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Record>
     */
    public function paginate(
        ?string $list = null,
        array $filters = [],
        ?string $sort = null,
        string $direction = 'asc',
        int $page = 1,
        ?int $perPage = null,
    ): LengthAwarePaginator {
        return $this->readList($list, $filters, $sort, $direction, $page, $perPage)[0];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Record>
     *
     * @internal
     */
    public function paginateForApi(
        Api $api,
        ?string $list = null,
        array $filters = [],
        ?string $sort = null,
        string $direction = 'asc',
        int $page = 1,
        ?int $perPage = null,
    ): LengthAwarePaginator {
        return $this->readList($list, $filters, $sort, $direction, $page, $perPage, $api)[0];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{LengthAwarePaginator<int, Record>, ListSelection, Table}
     *
     * @internal
     */
    public function readList(
        ?string $list,
        array $filters,
        ?string $sort,
        string $direction,
        int $page,
        ?int $perPage,
        ?Api $api = null,
        ?Table $mount = null,
    ): array {
        $this->authorizeViewAny();

        $previous = $this->readingTable;
        $table = $this->readingTable = $mount === null ? $this->getTable() : $this->getTableForMount($mount);

        try {
            $definition = $this->resolveList($list);
            $definition = $api?->applyToList($definition, $list) ?? $definition;
            $query = $this->scopedQuery($definition);
            $attributes = $this->getReadableAttributes($query->getModel(), $definition->getSourceOnly());
        } finally {
            $this->readingTable = $previous;
        }

        $columns = $mount === null ? null : ($mount->getColumns() ?? $table->getColumns() ?? []);
        $selection = $definition->select($attributes, $filters, $sort, $direction, $page, $perPage, $api?->getOnly(), $columns);

        foreach ($selection->values as $name => $value) {
            $query->where($query->qualifyColumn($selection->filters[$name]->getAttribute()), '=', $value);
        }

        if ($selection->sort !== null) {
            $query->orderBy($query->qualifyColumn($selection->sort), $selection->direction);
        }

        if ($selection->sort !== $query->getModel()->getKeyName()) {
            $query->orderBy($query->getModel()->getQualifiedKeyName(), $selection->direction);
        }

        $results = $query->paginate($selection->perPage, [$query->qualifyColumn('*')], page: $page);
        $results->setCollection($results->getCollection()->toBase());
        $results->through(fn (Model $record): Record => $this->toRecord($record, $selection->attributes));

        return [$results, $selection, $table];
    }

    /**
     * @param  array<string, Attribute>  $attributes
     * @return array<string, Attribute>
     */
    protected function visibleAttributes(Model $record, array $attributes): array
    {
        if ($record->getVisible() !== []) {
            $attributes = array_intersect_key($attributes, array_flip($record->getVisible()));
        }

        return array_diff_key($attributes, array_flip($record->getHidden()));
    }

    /** @param array<string, Attribute> $attributes */
    protected function toRecord(Model $record, array $attributes): Record
    {
        $key = $record->getKey();

        if ((! is_int($key)) && (! is_string($key))) {
            throw new LogicException('The resource query must include an integer or string model key.');
        }

        $values = [];

        foreach ($this->visibleAttributes($record, $attributes) as $definition) {
            $attribute = $definition->getName();

            if (! $record->hasAttribute($attribute)) {
                throw new LogicException("Missing resource attribute [{$attribute}].");
            }

            $values[$attribute] = $record->getAttributeValue($attribute);
        }

        return app(Record::class, ['key' => $key, 'attributes' => $values]);
    }
}

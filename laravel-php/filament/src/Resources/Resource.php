<?php

namespace Filament\Resources;

use Closure;
use Filament\Actions\Concerns\HasActions;
use Filament\Context;
use Filament\Panel;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use ReflectionMethod;
use ReflectionProperty;

class Resource
{
    use Concerns\BelongsToTenant;
    use Concerns\EvaluatesResourceCallbacks;
    use Concerns\HasApi;
    use Concerns\HasLabels;
    use Concerns\HasNavigation;
    use Concerns\HasPages;
    use Concerns\ReadsModels;
    use HasActions;

    /** @var class-string<Model> | null */
    protected ?string $model = null;

    protected ?string $slug = null;

    private ?string $registeredSlug = null;

    /** @var array<string, Panel> */
    private array $panels = [];

    /** @var list<Closure> */
    protected array $queryModifiers = [];

    protected ?Closure $authorizeResourceUsing = null;

    protected ?Closure $authorizeRecordUsing = null;

    protected ?Closure $readIdentifierUsing = null;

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
    final public function registerOnPanel(Panel $panel, string $slug): void
    {
        if (($this->registeredSlug !== null) && ($this->registeredSlug !== $slug)) {
            throw new LogicException('A registered resource must keep the same slug.');
        }

        $this->registeredSlug = $slug;
        $this->panels[$panel->getId()] = $panel;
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
            return array_values($this->getTableDefinition()->getBoundAttributes());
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
        return $this->getTableForList(null);
    }

    /**
     * Fills the table's query with the list's records from the resource
     * registered on the request's panel, so its restrictions and tenancy apply.
     */
    public function getTableForList(?string $list): Table
    {
        $table = $this->getTableDefinition();
        $slug = $this->getSlug();
        $class = static::class;
        $model = $this->getModel();

        if ($table->getKey() === 'table') {
            $table->key($slug);
        }

        $previous = $this->readingTable;
        $this->readingTable = $table;

        try {
            $definition = $this->resolveList($list);
        } finally {
            $this->readingTable = $previous;
        }

        return $table
            ->listDefaults($definition)
            ->query(static function (Request $request) use ($slug, $class, $model, $list): Builder {
                $resource = Panel::fromRequest($request)->getResource($slug);

                if (($resource::class !== $class) || ($resource->getModel() !== $model)) {
                    throw new LogicException("The panel's [{$slug}] resource isn't the resource this table belongs to.");
                }

                $resource->authorizeViewAny();

                return $resource->scopedQuery($resource->resolveList($list));
            });
    }

    public function configureTable(Table $table): Table
    {
        return $table;
    }

    /** The table that supplies inferred attributes and list defaults. */
    protected function getTableDefinition(): Table
    {
        return $this->readingTable ?? $this->configureTable($this->table === null ? Table::make() : clone $this->table);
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

        $defaults = $this->getTableDefinition()->getListDefaults();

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
        // @phpstan-ignore filament.directQuery (`scopedQuery()` enforces resource-specific ownership after this overridable hook.)
        return $this->getModel()::query();
    }

    /** @return Builder<Model> */
    /**
     * @return Builder<Model>
     *
     * @internal
     */
    public function scopedQuery(?RecordList $list = null): Builder
    {
        $source = $this->getEloquentQuery();
        $ownership = $this->prepareTenantQuery($source);
        $query = $this->modelQuery($source);
        $ownership?->scope($query);

        foreach ([...$this->queryModifiers, ...($list?->resolveQueryModifiers() ?? [])] as $modify) {
            // @phpstan-ignore filament.directQuery (Isolate each modifier so it can only restrict the scoped query.)
            $scope = $query->getModel()->newModelQuery();

            if ($ownership !== null) {
                $scope->withGlobalScope(Panel::fromRequest(request())->getTenancyScopeName(), $ownership->scope(...));
            }

            $result = $this->evaluate($modify, ['query' => $scope]);

            if (($result !== null) && ($result !== $scope)) {
                throw new LogicException('Modify the supplied resource query instead of replacing it.');
            }

            $this->restrictQuery($query, $scope->applyScopes());
        }

        return $query;
    }

    public function readIdentifierUsing(?Closure $callback): static
    {
        $this->readIdentifierUsing = $callback;

        return $this;
    }

    public function hasReadIdentifier(): bool
    {
        return $this->readIdentifierUsing !== null;
    }

    public function getReadIdentifier(Model $record): ?string
    {
        if ($this->readIdentifierUsing === null) {
            return null;
        }

        $version = $this->evaluate($this->readIdentifierUsing, ['record' => $record]);

        if (! is_int($version) && ! is_string($version)) {
            throw new LogicException('A read identifier must be a string or integer.');
        }

        $tenant = request()->attributes->get('filament.tenant');

        return hash_hmac('sha256', serialize([
            request()->route('filamentPanel'), $tenant instanceof Model ? $tenant->getKey() : null,
            Context::currentUser()?->getAuthIdentifier(), $this->getSlug(), $record::class,
            $record->getConnection()->getName(), $record->getKey(), $version,
        ]), Crypt::getKey());
    }

    protected function resolveRecord(int | string $key): ?Model
    {
        $query = $this->scopedQuery();

        return $query->whereKey($key)->first([$query->qualifyColumn('*')]);
    }

    /**
     * @param  Builder<Model> | null  $query
     *
     * @internal
     */
    public function resolveActionRecord(int | string $key, ?Builder $query = null, bool $lock = false): Model
    {
        if ($query === null) {
            return $this->resolveRecord($key) ?? throw (new ModelNotFoundException)->setModel($this->getModel(), [$key]);
        }

        if ($lock) {
            // SQLite ignores `FOR UPDATE`. Reserve the writer before reading, even in a deferred transaction.
            if ($query->getQuery()->getGrammar() instanceof SQLiteGrammar) {
                (clone $query)->toBase()->whereRaw('0 = 1')->update([$query->getModel()->getKeyName() => null]);
            }

            $query->lockForUpdate();
        }

        return $query->whereKey($key)->firstOrFail([$query->qualifyColumn('*')]);
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function filterActionResult(Model $record, array $data): array
    {
        if (! $this->canViewAny() || ! $this->canView($record)) {
            return [];
        }

        return array_intersect_key($data, $this->getReadableAttributes($record, array_keys($data)));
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
     * @return array{LengthAwarePaginator<int, Record>, ListSelection}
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
    ): array {
        [$query, $selection] = $this->listQuery($list, $filters, $sort, $direction, $page, $perPage, $api);

        return [$this->paginateQuery($query, $selection, $page, validateInput: $api !== null), $selection];
    }

    /**
     * @param  list<int | string>  $keys
     * @param  array<string, mixed>  $filters
     */
    public function selectRecords(array $keys, ?string $list = null, array $filters = []): RecordSelection
    {
        return RecordSelection::capture($this, $list, $filters, $keys, false);
    }

    /**
     * @param  list<int | string>  $except
     * @param  array<string, mixed>  $filters
     */
    public function selectAllRecords(?string $list = null, array $filters = [], array $except = []): RecordSelection
    {
        return RecordSelection::capture($this, $list, $filters, $except, true);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{Builder<Model>, array<string, scalar>, array<string, string>}
     *
     * @internal
     */
    public function selectionQuery(?string $list, array $filters, bool $validateInput = false): array
    {
        [$query, $selection] = $this->listQuery($list, $filters);
        $this->applyListFilters($query, $selection, $validateInput);
        ksort($selection->values);
        $attributes = [];

        foreach ($selection->values as $name => $value) {
            $attributes[$name] = $selection->filters[$name]->getAttribute();
        }

        return [$query, $selection->values, $attributes];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{Builder<Model>, ListSelection}
     */
    private function listQuery(?string $list, array $filters, ?string $sort = null, string $direction = 'asc', int $page = 1, ?int $perPage = null, ?Api $api = null): array
    {
        $this->authorizeViewAny();

        $previous = $this->readingTable;
        $this->readingTable = $this->getTableDefinition();

        try {
            $definition = $this->resolveList($list);
            $definition = $api?->applyToList($definition, $list) ?? $definition;
            $query = $this->scopedQuery($definition);
            $attributes = $this->getReadableAttributes($query->getModel(), $definition->getSourceOnly());
        } finally {
            $this->readingTable = $previous;
        }

        return [$query, $definition->select($attributes, $filters, $sort, $direction, $page, $perPage, $api?->getOnly())];
    }
}

<?php

namespace Filament\Resources;

use Closure;
use Filament\Actions\ActionRecords;
use Filament\Actions\Concerns\HasActions;
use Filament\Actions\ParentRelationship;
use Filament\Agents\Concerns\HasAgent;
use Filament\Auth\ModelAuthorization;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Pages\Concerns\HasErrorNotifications;
use Filament\Panel;
use Filament\Schema;
use Filament\Subject\DisplaySubject;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use ReflectionMethod;

class Resource
{
    use Concerns\BelongsToParent;
    use Concerns\BelongsToTenant;
    use Concerns\CanBeInspected;
    use Concerns\EvaluatesResourceCallbacks;
    use Concerns\HasApi;
    use Concerns\HasDataSource;
    use Concerns\HasGlobalSearch;
    use Concerns\HasLabels;
    use Concerns\HasNavigation;
    use Concerns\HasPages;
    use Concerns\HasRecordSource;
    use Concerns\ReadsModels;
    use HasActions;
    use HasAgent;
    use HasErrorNotifications;

    /** @var class-string<Model> | null */
    protected ?string $model = null;

    protected ?string $slug = null;

    private ?string $registeredSlug = null;

    /** @var array<string, Panel> */
    private array $panels = [];

    /** @var list<Closure> */
    protected array $queryModifiers = [];

    protected ?Closure $authorizeResourceUsing = null;

    protected ?Closure $authorizeReorderUsing = null;

    protected ?Closure $authorizeCreateUsing = null;

    protected ?Schema $form = null;

    protected ?Schema $infolist = null;

    protected ?Closure $authorizeRecordUsing = null;

    protected ?Closure $authorizeEditUsing = null;

    /** @var array<string, Closure> */
    protected array $participantAuthorization = [];

    protected ?Closure $authorizeDeleteUsing = null;

    protected ?Closure $authorizeRestoreUsing = null;

    protected ?Closure $authorizeForceDeleteUsing = null;

    protected ?Closure $authorizeReplicateUsing = null;

    protected ?Closure $generationUsing = null;

    protected ?Closure $readIdentifierUsing = null;

    /** @var array<class-string<RelationManagers\RelationManager> | RelationManagers\RelationManager | RelationManagers\RelationGroup> */
    protected array $relations = [];

    /** @param array<class-string<RelationManagers\RelationManager> | RelationManagers\RelationManager | RelationManagers\RelationGroup> $relations */
    public function relations(array $relations): static
    {
        $this->relations = $relations;

        return $this;
    }

    /** @return array<class-string<RelationManagers\RelationManager> | RelationManagers\RelationManager | RelationManagers\RelationGroup> */
    public function getRelations(): array
    {
        return $this->relations;
    }

    /** @var list<string> | Closure */
    protected array | Closure $relationships = [];

    /** @param list<string> | Closure $relationships */
    public function relationships(array | Closure $relationships): static
    {
        $this->relationships = $relationships;

        return $this;
    }

    /** @return list<string> */
    public function getRelationships(): array
    {
        $relationships = $this->relationships instanceof Closure ? $this->evaluate($this->relationships) : $this->relationships;

        if (! is_array($relationships) || ! array_is_list($relationships)) {
            throw new LogicException('Expected a list of relationship names.');
        }

        return array_map(static fn (mixed $name): string => is_string($name) && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name) ? $name : throw new LogicException('Expected a direct relationship name.'), $relationships);
    }

    /** @var class-string<HasAttribute> | list<Attribute | AttributeGroup> | Closure | null */
    protected string | array | Closure | null $attributes = null;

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

    /** @internal */
    public function getActionRecords(): ActionRecords
    {
        $parent = $this->resolveParentRegistration();

        return app(ActionRecords::class, [
            'model' => $this->getSource() === null ? $this->getModel() : null,
            'resource' => $this,
            // A data source receives its verified parent through its callbacks instead of a relationship.
            'parent' => ($parent === null) || ($this->getSource() !== null) ? null : app(ParentRelationship::class, ['registration' => $parent]),
        ]);
    }

    /** @param class-string<Model> | null $model */
    public static function make(?string $model = null): static
    {
        return app(static::class, $model === null ? [] : ['model' => $model]);
    }

    /** @return class-string<Model> */
    public function getModel(): string
    {
        if ($this->source !== null) {
            throw new LogicException("Resource [{$this->getSlug()}] uses a data source, not an Eloquent model.");
        }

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
        return $this->slug ?? $this->source?->getName() ?? Str::kebab(Str::pluralStudly(class_basename($this->getModel())));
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

    public function authorizeParticipantUsing(?Closure $callback, ?string $name = null): static
    {
        $key = json_encode($name, JSON_THROW_ON_ERROR);

        if ($callback === null) {
            unset($this->participantAuthorization[$key]);
        } else {
            $this->participantAuthorization[$key] = $callback;
        }

        return $this;
    }

    /**
     * @return array<string, Closure>
     *
     * @internal
     */
    public function getParticipantAuthorizationCallbacks(): array
    {
        return $this->participantAuthorization;
    }

    public function authorizeDeleteUsing(Closure $callback): static
    {
        $this->authorizeDeleteUsing = $callback;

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

    public function authorizeReorderUsing(Closure $callback): static
    {
        $this->authorizeReorderUsing = $callback;

        return $this;
    }

    public function getReorderAuthorizationResponse(): Response
    {
        return $this->authorizationResponse('reorder', $this->authorizeReorderUsing);
    }

    final public function canReorder(): bool
    {
        return $this->getReorderAuthorizationResponse()->allowed();
    }

    final public function authorizeReorder(): void
    {
        $this->getReorderAuthorizationResponse()->authorize();
    }

    public function authorizeCreateUsing(Closure $callback): static
    {
        $this->authorizeCreateUsing = $callback;

        return $this;
    }

    public function getCreateAuthorizationResponse(): Response
    {
        return $this->authorizationResponse('create', $this->authorizeCreateUsing);
    }

    final public function canCreate(): bool
    {
        return $this->getCreateAuthorizationResponse()->allowed();
    }

    final public function authorizeCreate(): void
    {
        $this->getCreateAuthorizationResponse()->authorize();
    }

    public function getViewAuthorizationResponse(Model | Record $record): Response
    {
        return $this->authorizationResponse('view', $this->authorizeRecordUsing, $record);
    }

    private function authorizationResponse(string $ability, ?Closure $callback, Model | Record | null $record = null): Response
    {
        if ($this->source !== null && ! in_array($ability, ['viewAny', 'view'], true) && ! $this->source->supportsWrite($ability)) {
            return Response::deny();
        }

        return ModelAuthorization::inspect(
            $ability,
            $record ?? ($this->source === null ? $this->getModel() : Record::class),
            $callback === null ? null : fn (): mixed => $this->evaluate($callback, $record === null ? [] : ['record' => $record]),
        );
    }

    final public function canView(Model | Record $record): bool
    {
        return $this->getViewAuthorizationResponse($record)->allowed();
    }

    final public function authorizeView(Model | Record $record): void
    {
        $this->getViewAuthorizationResponse($record)->authorize();
    }

    public function authorizeEditUsing(Closure $callback): static
    {
        $this->authorizeEditUsing = $callback;

        return $this;
    }

    public function getEditAuthorizationResponse(Model | Record $record): Response
    {
        return $this->authorizationResponse('update', $this->authorizeEditUsing, $record);
    }

    final public function canEdit(Model | Record $record): bool
    {
        return $this->getEditAuthorizationResponse($record)->allowed();
    }

    final public function authorizeEdit(Model | Record $record): void
    {
        $this->getEditAuthorizationResponse($record)->authorize();
    }

    /** @internal */
    public function canReadFormAttribute(Model | Record $record, string $name): bool
    {
        if ($record instanceof Record) {
            return ($this->declaredAttributes([$name], forRecord: true)[$name] ?? null)?->canViewAttribute($record->attributes) ?? false;
        }

        if (! $this->hasDeclaredAttributes()) {
            return $this->visibleAttributes($record, [$name => Attribute::make($name)]) !== [];
        }

        return isset($this->viewableAttributes($this->readableDisplayAttributes($record, [$name]), $record)[$name]);
    }

    public function getDeleteAuthorizationResponse(Model | Record $record): Response
    {
        return $this->authorizationResponse('delete', $this->authorizeDeleteUsing, $record);
    }

    final public function canDelete(Model | Record $record): bool
    {
        return $this->getDeleteAuthorizationResponse($record)->allowed();
    }

    final public function authorizeDelete(Model | Record $record): void
    {
        $this->getDeleteAuthorizationResponse($record)->authorize();
    }

    public function authorizeRestoreUsing(Closure $callback): static
    {
        $this->authorizeRestoreUsing = $callback;

        return $this;
    }

    public function getRestoreAuthorizationResponse(Model $record): Response
    {
        return $this->authorizationResponse('restore', $this->authorizeRestoreUsing, $record);
    }

    final public function canRestore(Model $record): bool
    {
        return $this->getRestoreAuthorizationResponse($record)->allowed();
    }

    final public function authorizeRestore(Model $record): void
    {
        $this->getRestoreAuthorizationResponse($record)->authorize();
    }

    public function authorizeForceDeleteUsing(Closure $callback): static
    {
        $this->authorizeForceDeleteUsing = $callback;

        return $this;
    }

    public function getForceDeleteAuthorizationResponse(Model $record): Response
    {
        return $this->authorizationResponse('forceDelete', $this->authorizeForceDeleteUsing, $record);
    }

    final public function canForceDelete(Model $record): bool
    {
        return $this->getForceDeleteAuthorizationResponse($record)->allowed();
    }

    final public function authorizeForceDelete(Model $record): void
    {
        $this->getForceDeleteAuthorizationResponse($record)->authorize();
    }

    public function authorizeReplicateUsing(Closure $callback): static
    {
        $this->authorizeReplicateUsing = $callback;

        return $this;
    }

    public function getReplicateAuthorizationResponse(Model $record): Response
    {
        return $this->authorizationResponse('replicate', $this->authorizeReplicateUsing, $record);
    }

    final public function canReplicate(Model $record): bool
    {
        return $this->getReplicateAuthorizationResponse($record)->allowed();
    }

    final public function authorizeReplicate(Model $record): void
    {
        $this->getReplicateAuthorizationResponse($record)->authorize();
    }

    /** @param class-string<HasAttribute> | list<Attribute | AttributeGroup> | Closure | null $attributes */
    public function attributes(string | array | Closure | null $attributes): static
    {
        $this->attributes = $attributes;

        return $this;
    }

    /** @internal */
    public function hasDeclaredAttributes(): bool
    {
        return is_string($this->attributes) || $this->hasManualAttributes();
    }

    private function hasManualAttributes(): bool
    {
        return is_array($this->attributes) || ($this->attributes instanceof Closure) || (new ReflectionMethod($this, 'getAttributes')->getDeclaringClass()->getName() !== self::class);
    }

    /** @return list<Attribute | AttributeGroup> */
    public function getAttributes(): array
    {
        if ($this->attributes === null) {
            return $this->usesTableDefaults ? array_values($this->getTableDefinition()->getBoundAttributes()) : [];
        }

        $attributes = $this->attributes instanceof Closure
            ? $this->evaluate($this->attributes)
            : $this->attributes;

        if (is_string($attributes)) {
            return Attribute::fromEnum($attributes);
        }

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
     * @param  array<string, true>  $declared
     * @return array<string, Attribute>
     */
    protected function getReadableAttributes(Model $model, ?array $only, array &$declared = []): array
    {
        $attributes = $this->readableDisplayAttributes($model, $only, $declared);
        $columns = $this->usesTableDefaults ? $this->getTableDefinition()->getColumns() : null;

        return array_filter($attributes, static fn (string $name): bool => ! str_contains($name, '.') && ! (isset($columns[$name]) && $columns[$name]->hasAggregate()), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @internal
     *
     * @param  list<string> | null  $only
     * @param  array<string, true>  $declared
     * @return array<string, Attribute>
     */
    public function readableDisplayAttributes(Model $model, ?array $only, array &$declared = []): array
    {
        return $this->visibleAttributes($model, $this->declaredAttributes($only, $declared));
    }

    /**
     * @internal
     *
     * @param  list<string> | null  $only
     * @param  array<string, true>  $declared
     * @return array<string, Attribute>
     */
    public function declaredAttributes(?array $only = null, array &$declared = [], bool $forRecord = false, bool $forWrite = false): array
    {
        $attributes = [];
        $provider = [];
        $allowedNames = $forWrite ? null : ($forRecord ? $this->source?->getRecordOnly() : $this->source?->getOnly());

        foreach ($this->source?->getAttributes() ?? [] as $attribute) {
            $provider[$attribute->getName()] = $attribute;
        }

        if ($allowedNames !== null) {
            $only = $only === null ? $allowedNames : array_intersect($only, $allowedNames);
        }

        foreach ($this->getAttributes() as $definition) {
            $allowed = $forWrite || (! $definition instanceof AttributeGroup) || $this->allowsRead($definition);

            foreach ($definition instanceof AttributeGroup ? $definition->getAttributes() : [$definition] as $attribute) {
                $name = $attribute->getName();

                if (($name === '') || isset($declared[$name])) {
                    throw new LogicException("Invalid or duplicate resource attribute [{$name}].");
                }

                $declared[$name] = true;

                if ($provider !== []) {
                    $original = $provider[$name] ?? throw new LogicException("Unknown data source attribute [{$name}].");
                    $case = $original->getAttributeCase();

                    if ($attribute->getAttributeCase() !== null && $attribute->getAttributeCase() !== $case) {
                        throw new LogicException("Use the data source's attribute case for [{$name}].");
                    }

                    $attribute = $attribute->forSource($original);
                }

                if ($forWrite || ($allowed && (($only === null) || in_array($name, $only, true)) && $this->allowsRead($attribute))) {
                    $attributes[$name] = $attribute;
                }
            }
        }

        // Inherited choices can refer to source attributes this resource doesn't expose.
        $declared += array_fill_keys(array_keys($provider), true);

        return $attributes;
    }

    public function form(?Schema $form): static
    {
        $this->form = $form;

        return $this;
    }

    public function getForm(): Schema
    {
        return $this->configureForm($this->form === null ? Schema::make() : Schema::forConfiguration($this->form));
    }

    public function configureForm(Schema $schema): Schema
    {
        return $schema;
    }

    public function infolist(?Schema $infolist): static
    {
        $this->infolist = $infolist;

        return $this;
    }

    public function getInfolist(): Schema
    {
        return $this->configureInfolist($this->infolist === null ? Schema::make() : Schema::forConfiguration($this->infolist));
    }

    public function configureInfolist(Schema $schema): Schema
    {
        return $schema;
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
        [$table, $definition] = $this->resolveTableList($list);

        return $table
            ->listDefaults($definition, $this->getSlug(), $list, $this->getPluralModelLabel())
            ->query($this->registeredResource());
    }

    /**
     * @return array{Table, RecordList}
     *
     * @internal
     */
    public function resolveTableList(?string $list): array
    {
        $previous = $this->readingTable;
        $this->readingTable = $this->getTableDefinition();

        try {
            return [$this->readingTable, $this->resolveList($list)];
        } finally {
            $this->readingTable = $previous;
        }
    }

    /** @return Closure(Request): self */
    private function registeredResource(): Closure
    {
        $slug = $this->getSlug();
        $class = static::class;
        $source = $this->source ?? $this->getModel();

        return static function (Request $request) use ($slug, $class, $source): Resource {
            $resource = Panel::fromRequest($request)->getResource($slug);

            if (($resource::class !== $class) || (($resource->getSource() ?? $resource->getModel()) !== $source)) {
                throw new LogicException("The panel's [{$slug}] resource isn't the resource this table belongs to.");
            }

            return $resource;
        };
    }

    /** @return Closure(Request): DisplaySubject */
    public function getRecordSubject(int | string | Closure $key): Closure
    {
        $registered = $this->registeredResource();

        return static function (Request $request) use ($registered, $key): DisplaySubject {
            $record = null;
            $preloaded = [];
            $resource = $registered($request);

            $find = static function () use ($resource, $key, &$record, &$preloaded): Model | Record {
                if ($record === null) {
                    $id = $key instanceof Closure ? $resource->evaluate($key) : $key;

                    if (! is_int($id) && ! is_string($id)) {
                        throw new LogicException('Expected a record key.');
                    }

                    if ($resource->source !== null) {
                        return $record = $resource->findSourceRecord($id) ?? abort(404);
                    }

                    $record = $resource->findViewableRecord($id) ?? abort(404);
                    $preloaded = $record->getRelations();
                }

                return $record;
            };

            return app(DisplaySubject::class, [
                'read' => static function (?array $paths) use ($resource, $find, &$preloaded): array {
                    $record = $find();

                    return $record instanceof Record ? $resource->getViewData($record, $paths) : $resource->displayValues($record, $paths, $preloaded);
                },
                'record' => $find,
                'model' => $resource->source === null ? $resource->getModel() : null,
            ]);
        };
    }

    /**
     * @param  array<array-key, mixed> | null  $paths
     * @param  array<array-key, mixed>  $preloaded
     * @return array<string, mixed>
     *
     * @internal
     */
    public function getViewData(Model | Record $record, ?array $paths, array $preloaded = []): array
    {
        if ($record instanceof Record) {
            $only = $paths === null ? null : array_values(array_filter($paths, is_string(...)));

            return $this->sourceRecord($record, $this->declaredAttributes($only, forRecord: true))->attributes;
        }

        if ($this->hasDeclaredAttributes()) {
            $attributes = $this->viewableAttributes($this->readableDisplayAttributes($record, $paths === null ? null : array_values(array_filter($paths, is_string(...)))), $record);

            // Collection fields load their own authorized rows and options, never a scalar column.
            foreach (array_keys($attributes) as $path) {
                $name = Str::before($path, '.');

                if ($name !== $path && method_exists($record, $name) && in_array((string) new ReflectionMethod($record, $name)->getReturnType(), [HasMany::class, BelongsToMany::class], true)) {
                    unset($attributes[$path]);
                }
            }

            return $this->displayValues($record, $paths, $preloaded, $attributes);
        }

        $paths ??= array_keys($record->getAttributes());
        $attributes = [];

        foreach (array_filter($paths, is_string(...)) as $path) {
            $attributes[$path] = Attribute::make($path);
        }

        return $this->displayValues($record, $paths, $preloaded, $this->visibleAttributes($record, $attributes));
    }

    /** @internal */
    public function canViewRelationship(Model $record, string $name, ?string $field = null): bool
    {
        if (! in_array($name, $this->getRelationships(), true)) {
            return false;
        }

        $path = $field === null ? $name : $name . '.' . $field;

        if (! $this->hasDeclaredAttributes()) {
            return (bool) $this->visibleAttributes($record, [$path => Attribute::make($path)]);
        }

        return array_any($this->readableDisplayAttributes($record, $field === null ? null : [$path]), static fn (Attribute $attribute): bool => str_starts_with($attribute->getName(), $name . '.') && $attribute->canViewAttribute($record));
    }

    /** @internal */
    public function getViewItem(Model $parent, string $name, Model $item): DisplaySubject
    {
        return app(DisplaySubject::class, [
            'record' => static fn (): Model => $item,
            'read' => function (?array $paths) use ($parent, $name, $item): array {
                $values = [];

                foreach ($paths ?? array_keys($item->getAttributes()) as $field) {
                    if (is_string($field) && $item->hasAttribute($field) && $this->visibleAttributes($item, [$field => Attribute::make($field)]) && $this->canViewRelationship($parent, $name, $field)) {
                        $values[$field] = $item->getAttributeValue($field);
                    }
                }

                return $values;
            },
        ]);
    }

    /**
     * @param  array<array-key, mixed> | null  $paths
     * @param  array<array-key, mixed>  $preloaded
     * @param  array<string, Attribute> | null  $attributes
     * @return array<string, mixed>
     */
    private function displayValues(Model $record, ?array $paths, array $preloaded, ?array $attributes = null): array
    {
        $attributes ??= $this->viewableAttributes($this->readableDisplayAttributes($record, $paths === null ? null : array_values(array_filter($paths, is_string(...)))), $record);
        $columns = $this->getTableDefinition()->getColumns() ?? [];
        $relationships = null;

        foreach (array_keys($attributes) as $path) {
            if (isset($columns[$path]) && $columns[$path]->hasAggregate()) {
                unset($attributes[$path]);

                continue;
            }

            if (! str_contains($path, '.')) {
                continue;
            }

            $relationships ??= $this->getRelationships();

            if (! in_array(Str::beforeLast($path, '.'), $relationships, true)) {
                unset($attributes[$path]);
            }
        }

        $this->loadRelatedAttributes($record, $attributes, $preloaded);
        $values = [];

        foreach ($attributes as $path => $attribute) {
            if (str_contains($path, '.')) {
                $values += $this->relatedValues($record, $path);
            } elseif ($record->hasAttribute($path)) {
                $values[$path] = $record->getAttributeValue($path);
            }
        }

        return $values;
    }

    /**
     * @param  array<string, Attribute>  $attributes
     * @param  array<array-key, mixed>  $preloaded
     */
    private function loadRelatedAttributes(Model $record, array $attributes, array $preloaded): void
    {
        $related = array_filter($attributes, static fn (Attribute $attribute): bool => str_contains($attribute->getName(), '.')
            && ! array_key_exists(Str::before($attribute->getName(), '.'), $preloaded));

        if ($related === []) {
            return;
        }

        // @phpstan-ignore filament.directQuery (Only eager load relationships on the authorized model. Eloquent applies the related model's panel tenant scope.)
        $query = $record->newModelQuery();
        $this->selectAttributes($query, $related);
        $query->eagerLoadRelations([$record]);
    }

    /**
     * @param  array<string, Attribute>  $requested
     * @param  array<string, mixed>  $aggregates
     * @param  array<string, true>  $declared
     * @return array<string, Attribute>
     *
     * @internal
     */
    public function readableTableAttributes(Model $model, Table $table, RecordList $list, array $requested, array $aggregates, array &$declared = []): array
    {
        if ($list->hasExplicitOnly() && ($only = $list->getOnly()) !== null) {
            $requested = array_intersect_key($requested, array_flip($only));
        }

        foreach ($table->getColumns() ?? [] as $name => $column) {
            if ($column->hasAggregate() && ! isset($aggregates[$name])) {
                unset($requested[$name]);
            }
        }

        if (! $this->hasDeclaredAttributes()) {
            return $this->visibleAttributes($model, $requested);
        }

        return $this->readableDisplayAttributes($model, array_keys($requested), $declared);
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
        if ($this->list === null || $this->source?->hasDefaultList() === false) {
            return null;
        }

        if (($this->source !== null) || ! $this->usesTableDefaults) {
            return $this->configureList(clone $this->list);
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
        return $this->source?->hasDefaultList() === false ? [] : $this->lists;
    }

    public function resolveList(?string $name = null): RecordList
    {
        $default = $this->getList();

        if ($name === null && $default === null) {
            throw new InvalidArgumentException('This resource has no default list.');
        }

        // Resolve the provider's restrictions for this caller, not during route registration.
        if ($this->source?->hasDefaultList()) {
            $provider = $this->isInspecting ? $this->source->getList() : $this->source->resolveResourceList();
            $default = $default?->forSource($provider) ?? $provider;
        }

        if ($name === null) {
            return $default;
        }

        if ($name === '') {
            throw new InvalidArgumentException('Unknown resource list.');
        }

        $list = $this->getLists()[$name] ?? throw new InvalidArgumentException('Unknown resource list.');

        if ($this->source !== null && $default !== null) {
            return $list->forSource($default);
        }

        return $default === null ? $list : $list->withDefaults($default);
    }

    /** @return Builder<Model> */
    protected function getEloquentQuery(): Builder
    {
        // @phpstan-ignore filament.directQuery (`scopedQuery()` enforces resource-specific ownership after this overridable hook.)
        return $this->getModel()::query();
    }

    /**
     * @return Builder<Model>
     *
     * @internal
     */
    public function scopedQuery(?RecordList $list = null, PaginationMode $mode = PaginationMode::Default, ?Closure $modifyQueryUsing = null, bool $withTrashed = false): Builder
    {
        return $this->prepareListQuery($list, $mode, $modifyQueryUsing)($withTrashed);
    }

    /**
     * Check tenancy and resource access before resolving the caller's filters.
     *
     * @return Closure(bool): Builder<Model>
     *
     * @internal
     */
    public function prepareListQuery(?RecordList $list, PaginationMode $mode, ?Closure $modifyQueryUsing = null): Closure
    {
        return $this->prepareResourceQuery($this->getEloquentQuery(), $list, $mode, $modifyQueryUsing);
    }

    /** @return Builder<Model> */
    public function getRecordRouteBindingEloquentQuery(): Builder
    {
        return $this->getEloquentQuery();
    }

    /** @param  (Closure(Builder<Model>): (Builder<Model> | null)) | null  $modifyQuery */
    public function resolveRecordRouteBinding(int | string $key, ?Closure $modifyQuery = null): ?Model
    {
        $source = $this->getRecordRouteBindingEloquentQuery();

        if ($modifyQuery !== null) {
            $source = $modifyQuery($source) ?? $source;
        }

        $query = $this->prepareResourceQuery($source)(false);
        $record = $query->getModel()->resolveRouteBindingQuery($query, $key)->first();

        if ($record !== null && self::isRecordTrashed($record) && (! $this->canView($record) || (! $this->canRestore($record) && ! $this->canForceDelete($record)))) {
            return null;
        }

        return $record;
    }

    /** @internal */
    final public function canReuseRouteRecord(Model $record, string $key): bool
    {
        // A custom binding or request-dependent query can change which row the destination resolves.
        $id = $record->getKey();
        $scopes = $record->getGlobalScopes();
        unset($scopes[SoftDeletingScope::class], $scopes[Panel::fromRequest(request())->getTenancyScopeName()]);

        return $scopes === [] && $this->queryModifiers === [] && ! self::isRecordTrashed($record)
            && $record->getRouteKeyName() === $record->getKeyName() && (is_int($id) ? (string) $id : $id) === $key
            && new ReflectionMethod($this, 'getEloquentQuery')->getDeclaringClass()->name === self::class
            && new ReflectionMethod($this, 'getRecordRouteBindingEloquentQuery')->getDeclaringClass()->name === self::class
            && new ReflectionMethod($this, 'resolveRecordRouteBinding')->getDeclaringClass()->name === self::class
            && new ReflectionMethod($record, 'resolveRouteBindingQuery')->getDeclaringClass()->name === Model::class;
    }

    /** @internal */
    public static function isRecordTrashed(Model $record): bool
    {
        return method_exists($record, 'trashed') && $record->trashed();
    }

    /**
     * @param  Builder<Model>  $source
     * @return Closure(bool): Builder<Model>
     */
    private function prepareResourceQuery(Builder $source, ?RecordList $list = null, PaginationMode $mode = PaginationMode::Default, ?Closure $modifyQueryUsing = null): Closure
    {
        $ownership = $this->prepareTenantQuery($source);
        $parentRecord = $this->getParentRecord();
        $scopes = [];
        $modifiers = [...$this->queryModifiers, ...($list?->resolveQueryModifiers() ?? [])];

        if ($modifyQueryUsing !== null) {
            $modifiers[] = $modifyQueryUsing;
        }

        foreach ($modifiers as $modify) {
            // @phpstan-ignore filament.directQuery (Isolate each modifier so it can only restrict the scoped query.)
            $scope = $source->getModel()->newModelQuery();

            if ($ownership !== null) {
                $scope->withGlobalScope(Panel::fromRequest(request())->getTenancyScopeName(), $ownership->scope(...));
            }

            $result = $this->evaluate($modify, ['query' => $scope]);

            if (($result !== null) && ($result !== $scope)) {
                throw new LogicException('Modify the supplied resource query instead of replacing it.');
            }

            $scopes[] = $scope->applyScopes();
        }

        return function (bool $withTrashed) use ($source, $ownership, $parentRecord, $scopes, $mode): Builder {
            $query = $this->modelQuery($source, $mode, $withTrashed);
            $ownership?->scope($query);

            if ($parentRecord !== null) {
                $this->scopeQueryToParent($query, $parentRecord);
            }

            foreach ($scopes as $scope) {
                $this->restrictQuery($query, $scope, $mode);
            }

            return $query;
        };
    }

    public function generationUsing(?Closure $callback): static
    {
        $this->generationUsing = $callback;

        return $this;
    }

    public function getGeneration(Model | Record $record): string | int | null
    {
        if ($this->generationUsing === null) {
            return null;
        }

        $generation = $this->evaluate($this->generationUsing, ['record' => $record]);

        if (! is_int($generation) && ! is_string($generation)) {
            throw new LogicException('`generationUsing()` must return a string or integer.');
        }

        return $generation;
    }

    public function readIdentifierUsing(?Closure $callback): static
    {
        $this->readIdentifierUsing = $callback;

        return $this;
    }

    public function hasReadIdentifier(): bool
    {
        return $this->readIdentifierUsing !== null || $this->generationUsing !== null;
    }

    public function getReadIdentifier(Model | Record $record): ?string
    {
        $generation = $this->getGeneration($record);

        if ($this->readIdentifierUsing === null && $generation === null) {
            return null;
        }

        $version = $this->readIdentifierUsing === null ? null : $this->evaluate($this->readIdentifierUsing, ['record' => $record]);

        if ($this->readIdentifierUsing !== null && ! is_int($version) && ! is_string($version)) {
            throw new LogicException('A read identifier must be a string or integer.');
        }

        $tenant = request()->attributes->get('filament.tenant');

        return hash_hmac('sha256', serialize([
            request()->route('filamentPanel'), $tenant instanceof Model ? $tenant->getKey() : null,
            Context::currentUser()?->getAuthIdentifier(), $this->getSlug(), $record::class,
            $record instanceof Record ? $this->source?->getName() : $record->getConnection()->getName(),
            $record instanceof Record ? (string) $record->key : $record->getKey(), $version,
            ...($generation === null ? [] : [$generation]),
            ...($this->isNested() ? [$this->getParentRouteKeys()] : []),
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

        return ActionRecords::find($query, $key, $lock);
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function filterActionResult(Model $record, array $data, ?Api $api): array
    {
        if (! $this->canViewAny() || ! $this->canView($record)) {
            return [];
        }

        $attributes = $api === null ? $this->getReadableAttributes($record, array_keys($data)) : $this->apiRecordAttributes($record, $api);

        return array_intersect_key($data, $this->viewableAttributes(array_intersect_key($attributes, $data), $record));
    }

    /** @param list<string> | null $only */
    public function find(int | string $key, ?array $only = null): ?Record
    {
        if ($this->source !== null) {
            $record = $this->findSourceRecord($key);

            return $record === null ? null : $this->sourceRecord($record, $this->declaredAttributes($only, forRecord: true));
        }

        $record = $this->findViewableRecord($key);

        if ($record === null) {
            return null;
        }

        return $this->toRecord($record, $this->getReadableAttributes($record, $only));
    }

    private function findViewableRecord(int | string $key): ?Model
    {
        if (! $this->canViewAny()) {
            return null;
        }

        $record = $this->resolveRecord($key);

        if (($record === null) || (! $this->canView($record))) {
            return null;
        }

        return $record;
    }

    /**
     * @internal
     *
     * @return array<string, Attribute>
     */
    public function getHistoryAttributes(Model $record): array
    {
        return $this->viewableAttributes($this->getReadableAttributes($record, null), $record);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, string>  $columnSearches
     * @return LengthAwarePaginator<int, Record> | Paginator<int, Record> | CursorPaginator<int, Record>
     */
    public function paginate(
        ?string $list = null,
        array $filters = [],
        ?string $sort = null,
        string $direction = 'asc',
        int $page = 1,
        ?int $perPage = null,
        ?string $cursor = null,
        ?string $search = null,
        array $columnSearches = [],
        ?string $grouping = null,
        ?string $groupingDirection = null,
    ): LengthAwarePaginator | Paginator | CursorPaginator {
        if ($this->source !== null) {
            return $this->sourcePage($list, $filters, $sort, $direction, $page, $perPage, $cursor, $search, $columnSearches, $grouping, $groupingDirection);
        }

        [$query, $selection] = $this->listQuery($list, $filters, $sort, $direction, $page, $perPage, search: $search, columnSearches: $columnSearches, grouping: $grouping, groupingDirection: $groupingDirection);

        return $this->paginateQuery($query, $selection, $page, false, $cursor, ['resource', $this->getSlug(), $list]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, string>  $columnSearches
     * @param  array{all?: list<string>, page?: list<string>, groups?: list<string>}  $summaries
     * @return array{LengthAwarePaginator<int, Record> | Paginator<int, Record> | CursorPaginator<int, Record>, array{all?: object, page?: object, groups?: list<array{id: string, key: ?string, values: object}>}}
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
        ?string $searchTerm = null,
        ?string $cursor = null,
        array $columnSearches = [],
        ?string $grouping = null,
        ?string $groupingDirection = null,
        array $summaries = [],
    ): array {
        if ($this->source !== null) {
            // A data source has no summaries, so any requested scope is unknown.
            if (($scope = array_key_first($summaries)) !== null) {
                throw new InvalidSelection("summaries.{$scope}");
            }

            return [$this->withoutTableDefaults(fn () => $this->sourcePage($list, $filters, $sort, $direction, $page, $perPage, $cursor, $searchTerm, $columnSearches, $grouping, $groupingDirection, $api)), []];
        }

        [$query, $selection, $definition] = $this->withoutTableDefaults(fn (): array => $this->listQuery($list, $filters, $sort, $direction, $page, $perPage, $api, search: $searchTerm, columnSearches: $columnSearches, grouping: $grouping, groupingDirection: $groupingDirection));
        $position = $selection->resolveCursor([$query->getModel()::class, 'api', $this->getSlug(), $list], $page, $cursor);
        $this->applyListFilters($query, $selection, true);
        $records = ($summaries === []) ? null : clone $query;
        $results = $this->paginateFilteredQuery($query, $selection, $page, $position);

        return [$results, $records === null ? [] : $this->summarizeForApi($records, $selection, $definition, $summaries, $results->items())];
    }

    /**
     * Summarizes every record a list matches, such as for a widget. Pass one summary ID for its value, or several for their values keyed by ID.
     *
     * @param  string | list<string>  $summaries
     * @param  array<string, mixed>  $filters
     * @param  array<string, string>  $columnSearches
     */
    public function summarize(string | array $summaries, ?string $list = null, array $filters = [], ?string $search = null, array $columnSearches = []): mixed
    {
        if ($this->source !== null) {
            throw new LogicException('A data source does not support summaries.');
        }

        $ids = (array) $summaries;
        [$query, $selection, $definition] = $this->listQuery($list, $filters, search: $search, columnSearches: $columnSearches);
        $this->applyListFilters($query, $selection, false);
        $available = $this->listSummaries($query, $selection, $definition->getSummarizers(), $ids, $this);

        if (array_diff($ids, array_keys($available->getSummarizers())) !== []) {
            throw new InvalidSelection('summaries');
        }

        $values = $available->all($ids);

        return is_string($summaries) ? $values[$summaries] : $values;
    }

    /**
     * Calculates the summaries an API read requests. Each requested summary must be one the list offers for that scope.
     *
     * @param  Builder<Model>  $records
     * @param  array{all?: list<string>, page?: list<string>, groups?: list<string>}  $requested
     * @param  array<int, Record>  $page
     * @return array{all?: object, page?: object, groups?: list<array{id: string, key: ?string, values: object}>}
     */
    private function summarizeForApi(Builder $records, ListSelection $selection, RecordList $list, array $requested, array $page): array
    {
        $summaries = $this->listSummaries($records, $selection, $list->getSummarizers(), array_values(array_unique(array_merge(...array_values($requested)))), $this);
        $offered = array_keys($summaries->getSummarizers());
        $result = [];

        foreach ($requested as $scope => $ids) {
            $allowed = match ($scope) {
                'all' => $list->hasAllTableSummary(),
                'page' => $list->hasPageSummary(),
                'groups' => $summaries->canSummarizeGroups(),
            };

            if ((! $allowed) || (array_diff($ids, $offered) !== [])) {
                throw new InvalidSelection("summaries.{$scope}");
            }
        }

        if (isset($requested['all'])) {
            $result['all'] = (object) $summaries->all($requested['all']);
        }

        if (isset($requested['page'])) {
            $result['page'] = (object) $summaries->page($requested['page'], array_values(array_map(static fn (Record $record): int | string => $record->key, $page)));
        }

        if (isset($requested['groups'])) {
            $keys = [];

            foreach ($page as $record) {
                $keys[$record->group['key'] ?? ''] = true;
            }

            $result['groups'] = [];

            foreach ($summaries->groups($requested['groups'], array_values(array_map(static fn (Record $record): int | string => $record->key, $page))) as $group) {
                if (isset($keys[$group['key'] ?? ''])) {
                    $result['groups'][] = ['id' => $selection->grouping?->getId() ?? '', 'key' => $group['key'], 'values' => (object) $group['values']];
                }
            }
        }

        return $result;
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
     * @return array{Builder<Model>, array<string, scalar | array<array-key, mixed>>, array<string, string>}
     *
     * @internal
     */
    public function selectionQuery(?string $list, array $filters, bool $validateInput = false): array
    {
        [$query, $selection] = $this->listQuery($list, $filters);
        $this->applyListFilters($query, $selection, $validateInput);
        ksort($selection->values);
        $attributes = array_intersect_key($selection->filterAttributes(), $selection->values);
        ksort($attributes);

        return [$query, $selection->values, $attributes];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, Attribute> | null  $attributes
     * @param  array<string, true>  $declared
     * @param  array<string, string>  $columnSearches
     * @return array{Builder<Model>, ListSelection, RecordList}
     */
    private function listQuery(?string $list, array $filters, ?string $sort = null, string $direction = 'asc', int $page = 1, ?int $perPage = null, Api | DataSource | null $reads = null, ?array $attributes = null, array $declared = [], ?string $search = null, array $columnSearches = [], bool $forOptions = false, ?string $grouping = null, ?string $groupingDirection = null): array
    {
        $this->authorizeViewAny();

        $previous = $this->readingTable;
        $table = $this->usesTableDefaults ? $this->getTableDefinition() : null;
        $this->readingTable = $table;

        try {
            $resolved = $this->resolveList($list);
            $definition = $reads?->applyToList($resolved, $list) ?? $resolved;
            $mode = $forOptions ? PaginationMode::Simple : $definition->getPaginationMode();
            $definition = (clone $definition)->paginationMode($mode);
            $getQuery = $this->prepareListQuery($definition, $mode);
            $prepared = $definition->prepareFilters($filters);
            $query = $getQuery($prepared->withTrashed);
            $model = $query->getModel();

            if ($attributes === null) {
                $attributes = $this->getReadableAttributes($model, $definition->getSourceOnly(), $declared);
            } else {
                $attributes = $this->visibleAttributes($model, $attributes);

                // A data source ignores the selection a list infers from the table.
                if ($resolved->hasExplicitOnly()) {
                    $attributes = array_intersect_key($attributes, array_flip($resolved->getOnly() ?? array_keys($attributes)));
                }
            }

            $selection = $definition->select(
                $attributes,
                $prepared,
                $sort,
                $direction,
                $page,
                $perPage,
                $reads?->getOnly(),
                table: $table,
                model: $model,
                fromApi: $reads instanceof Api,
                declared: $declared,
                search: $search,
                columnSearches: $columnSearches,
                grouping: $grouping,
                groupingDirection: $groupingDirection,
                groupAttributes: fn (array $requested): array => $this->groupingAttributes(
                    $model,
                    $this,
                    array_intersect_key($attributes, $requested) + $requested,
                    $reads instanceof DataSource ? $attributes : null,
                ),
                forOptions: $forOptions,
            );

            return [$query, $selection, $definition];
        } finally {
            $this->readingTable = $previous;
        }
    }
}

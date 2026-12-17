<?php

namespace Filament\Resources;

use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use ReflectionMethod;

class Resource
{
    use Concerns\EvaluatesResourceCallbacks;

    /** @var class-string<Model> | null */
    protected ?string $model = null;

    protected ?string $slug = null;

    /** @var list<Closure> */
    protected array $queryModifiers = [];

    protected ?Closure $authorizeRecordUsing = null;

    /** @var list<Attribute | AttributeGroup> | Closure */
    protected array | Closure $attributes = [];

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
        $this->slug = $slug;

        return $this;
    }

    public function getSlug(): string
    {
        return $this->slug ?? Str::kebab(Str::pluralStudly(class_basename($this->getModel())));
    }

    public function modifyQueryUsing(Closure $callback): static
    {
        $this->queryModifiers[] = $callback;

        return $this;
    }

    public function authorizeRecordUsing(Closure $callback): static
    {
        $this->authorizeRecordUsing = $callback;

        return $this;
    }

    public function getViewAuthorizationResponse(Model $record): Response
    {
        $user = Auth::userResolver()(null);
        $gate = Gate::forUser($user);
        $policy = $gate->getPolicyFor($record);

        if (is_object($policy) && method_exists($policy, 'view')) {
            $response = $gate->inspect('view', $record);
        } else {
            // Honor `Gate::before()` without reporting a policy evaluation when no `view()` method exists.
            $result = new ReflectionMethod($gate, 'callBeforeCallbacks')->invoke($gate, $user, 'view', [$record]);
            $response = match (true) {
                $result instanceof Response => $result,
                ($result === null) || $result => Response::allow(),
                default => Response::deny(),
            };
        }

        if ($response->denied() || ($this->authorizeRecordUsing === null)) {
            return $response;
        }

        $result = $this->evaluate($this->authorizeRecordUsing, ['record' => $record]);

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

    public function list(?RecordList $list): static
    {
        $this->list = $list;

        return $this;
    }

    public function getList(): ?RecordList
    {
        return $this->list;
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
        $this->restrictQuery($query, $source);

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
    private function restrictQuery(Builder $query, Builder $scope): void
    {
        $base = $scope->getQuery();
        $base->applyBeforeQueryCallbacks();

        if (isset($base->limit) || isset($base->offset) || isset($base->groupLimit) || isset($base->unions)) {
            throw new LogicException('Restrict resource records with query conditions, without limits, offsets or unions.');
        }

        if ($base->useWritePdo) {
            $query->useWritePdo();
        }

        // The model's table name may refer to the outer query when the source has an alias.
        if ($base->from !== $query->getQuery()->from) {
            $keys = $base->newQuery()->fromSub($base->reorder(), 'resource_scope')
                ->select('resource_scope.' . $query->getModel()->getKeyName());
            $query->whereIn($query->getModel()->getQualifiedKeyName(), $keys);

            return;
        }

        // Keep joins inside a key lookup so each model counts once.
        if ($base->joins || $base->groups || $base->havings) {
            $key = $query->getModel()->getQualifiedKeyName();
            $query->whereIn($key, $base->reorder()->select($key));

            return;
        }

        $query->getQuery()->addNestedWhereQuery($base);
    }

    protected function resolveRecord(int | string $key): ?Model
    {
        $query = $this->scopedQuery();

        return $query->whereKey($key)->first([$query->qualifyColumn('*')]);
    }

    /** @param list<string> | null $only */
    public function find(int | string $key, ?array $only = null): ?Record
    {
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
        $definition = $this->resolveList($list);
        $perPage = $definition->getPageSize($page, $perPage);

        $query = $this->scopedQuery($definition);
        $attributes = $this->getReadableAttributes($query->getModel(), $definition->getOnly());
        $definition->apply($query, $attributes, $filters, $sort, $direction);

        $results = $query->paginate($perPage, [$query->qualifyColumn('*')], page: $page);
        $results->setCollection($results->getCollection()->toBase());
        $results->through(fn (Model $record): Record => $this->toRecord($record, $attributes));

        return $results;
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

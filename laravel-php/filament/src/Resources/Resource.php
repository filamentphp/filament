<?php

namespace Filament\Resources;

use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Reflector;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use ReflectionAttribute;
use ReflectionFunction;

class Resource
{
    protected ?string $slug = null;

    protected ?Closure $modifyQueryUsing = null;

    protected ?Closure $authorizeRecordUsing = null;

    /** @var list<string> | Closure */
    protected array | Closure $attributes = [];

    /** @var array<string, RecordRead> */
    protected array $recordReads;

    /** @var array<string, ListRead> */
    protected array $listReads;

    /** @param class-string<Model> | null $model */
    public function __construct(protected ?string $model = null)
    {
        $this->reads([RecordRead::make(), ListRead::make()]);
    }

    /** @param class-string<Model> | null $model */
    public static function make(?string $model = null): static
    {
        return app(static::class, ['model' => $model]);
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
        $this->modifyQueryUsing = $callback;

        return $this;
    }

    public function authorizeRecordUsing(Closure $callback): static
    {
        $this->authorizeRecordUsing = $callback;

        return $this;
    }

    /** @param list<string> | Closure $attributes */
    public function attributes(array | Closure $attributes): static
    {
        $this->attributes = $attributes;

        return $this;
    }

    /** @return list<string> */
    public function getAttributes(object $access): array
    {
        $attributes = $this->attributes instanceof Closure
            ? $this->evaluate($this->attributes, ['access' => $access])
            : $this->attributes;

        if ((! is_array($attributes)) || (! array_is_list($attributes))) {
            throw new LogicException('Resource attributes must be a list of names.');
        }

        $names = [];

        foreach ($attributes as $attribute) {
            if ((! is_string($attribute)) || ($attribute === '')) {
                throw new LogicException('Resource attribute names must be non-empty strings.');
            }

            $names[] = $attribute;
        }

        return $names;
    }

    /** @param list<RecordRead | ListRead> $reads */
    public function reads(array $reads): static
    {
        $this->recordReads = [];
        $this->listReads = [];

        foreach ($reads as $read) {
            $name = $read->getName() ?? '';
            $registered = $read instanceof RecordRead ? $this->recordReads : $this->listReads;

            if (($read->getName() === '') || isset($registered[$name])) {
                throw new LogicException("Invalid or duplicate resource read [{$name}].");
            }

            if ($read instanceof RecordRead) {
                $this->recordReads[$name] = $read;
            } else {
                $this->listReads[$name] = $read;
            }
        }

        return $this;
    }

    /** @return Builder<Model> */
    protected function getEloquentQuery(object $access): Builder
    {
        $query = $this->getModel()::query();

        if ($this->modifyQueryUsing !== null) {
            $result = $this->evaluate($this->modifyQueryUsing, ['query' => $query, 'access' => $access]);

            if (($result !== null) && ($result !== $query)) {
                throw new LogicException('Modify the supplied resource query instead of replacing it.');
            }
        }

        return $query;
    }

    /** @return Builder<Model> */
    private function scopedQuery(object $access): Builder
    {
        $query = $this->getEloquentQuery($access);
        $base = $query->getQuery();

        if (isset($base->limit) || isset($base->offset) || isset($base->groupLimit) || isset($base->unions)) {
            throw new LogicException('Restrict resource records with query conditions, without limits, offsets or unions.');
        }

        // Group even a single raw predicate containing `OR` before adding the read's conditions.
        if ($base->wheres !== []) {
            $query->setQuery($base->cloneWithout(['wheres'])
                ->setBindings([], 'where')
                ->addNestedWhereQuery($base));
        }

        return $query;
    }

    protected function resolveRecord(object $access, int | string $key): ?Model
    {
        $query = $this->scopedQuery($access);

        return $query->whereKey($key)->first([$query->qualifyColumn('*')]);
    }

    public function find(object $access, int | string $key, ?string $read = null): ?Record
    {
        $definition = $this->recordReads[$read ?? ''] ?? throw new InvalidArgumentException('Unknown record read.');
        $record = $this->resolveRecord($access, $key);

        if ($record === null) {
            return null;
        }

        if ($this->authorizeRecordUsing !== null) {
            $result = $this->evaluate($this->authorizeRecordUsing, ['access' => $access, 'record' => $record]);

            if ($result instanceof Response ? $result->denied() : $result !== true) {
                return null;
            }
        }

        return $this->toRecord($record, $definition->selectAttributes($this->getAttributes($access)));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Record>
     */
    public function paginate(
        object $access,
        ?string $read = null,
        array $filters = [],
        ?string $sort = null,
        string $direction = 'asc',
        int $page = 1,
        ?int $perPage = null,
    ): LengthAwarePaginator {
        $definition = $this->listReads[$read ?? ''] ?? throw new InvalidArgumentException('Unknown list read.');
        $perPage = $definition->getPageSize($page, $perPage);

        $query = $this->scopedQuery($access);
        $query->reorder();
        $attributes = $this->visibleAttributes($query->getModel(), $definition->selectAttributes($this->getAttributes($access)));
        $definition->apply($query, $attributes, $filters, $sort, $direction);

        // Eloquent's default `count(*)` ignores `distinct()` on a membership join.
        $base = $query->toBase();
        $countDistinctKeys = ($base->distinct === true) && (! $base->groups) && (! $base->havings);
        $total = $base->getCountForPagination($countDistinctKeys ? [$query->getModel()->getQualifiedKeyName()] : ['*']);

        $results = $query->paginate($perPage, [$query->qualifyColumn('*')], page: $page, total: $total);
        $results->setCollection($results->getCollection()->toBase());
        $results->through(fn (Model $record): Record => $this->toRecord($record, $attributes));

        return $results;
    }

    /** @param array<string, object> $context */
    private function evaluate(Closure $callback, array $context): mixed
    {
        $arguments = [];

        foreach (new ReflectionFunction($callback)->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (isset($context[$name])) {
                $arguments[$name] = $context[$name];

                continue;
            }

            $class = Reflector::getParameterClassName($parameter);

            if (($class === null) || ($parameter->getAttributes(ContextualAttribute::class, ReflectionAttribute::IS_INSTANCEOF) !== [])) {
                continue;
            }

            foreach ($context as $object) {
                if (! $object instanceof $class) {
                    continue;
                }

                if (isset($arguments[$name])) {
                    throw new LogicException("Ambiguous resource parameter [{$name}]. Use the parameter name [access] or [record].");
                }

                $arguments[$name] = $object;
            }
        }

        return app()->call($callback, $arguments);
    }

    /**
     * @param  list<string>  $attributes
     * @return list<string>
     */
    protected function visibleAttributes(Model $record, array $attributes): array
    {
        if ($record->getVisible() !== []) {
            $attributes = array_intersect($attributes, $record->getVisible());
        }

        return array_values(array_diff($attributes, $record->getHidden()));
    }

    /** @param list<string> $attributes */
    protected function toRecord(Model $record, array $attributes): Record
    {
        $key = $record->getKey();

        if ((! is_int($key)) && (! is_string($key))) {
            throw new LogicException('The resource query must include an integer or string model key.');
        }

        $values = [];

        foreach ($this->visibleAttributes($record, $attributes) as $attribute) {
            if (! $record->hasAttribute($attribute)) {
                throw new LogicException("Missing resource attribute [{$attribute}].");
            }

            $values[$attribute] = $record->getAttributeValue($attribute);
        }

        return app(Record::class, ['key' => $key, 'attributes' => $values]);
    }
}

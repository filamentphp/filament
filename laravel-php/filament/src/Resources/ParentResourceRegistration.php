<?php

namespace Filament\Resources;

use Filament\AttributeInput;
use Filament\Contracts\HasAttribute;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Str;
use LogicException;
use ReflectionMethod;
use ReflectionNamedType;

class ParentResourceRegistration
{
    protected ?string $relationshipName = null;

    protected ?string $inverseRelationshipName = null;

    protected ?string $pageName = null;

    /** @var array<string, HasAttribute> */
    protected array $pivotAttributes = [];

    private ?Resource $childResource = null;

    /** @param \Filament\Resources\Resource | class-string<\Filament\Resources\Resource> $parentResource */
    public function __construct(
        protected Resource | string $parentResource,
    ) {}

    /** @param \Filament\Resources\Resource | class-string<\Filament\Resources\Resource> $parentResource */
    public static function make(Resource | string $parentResource): static
    {
        return app(static::class, ['parentResource' => $parentResource]);
    }

    public function relationship(?string $name): static
    {
        $this->relationshipName = $name;

        return $this;
    }

    public function inverseRelationship(?string $name): static
    {
        $this->inverseRelationshipName = $name;

        return $this;
    }

    public function page(?string $name): static
    {
        $this->pageName = $name;

        return $this;
    }

    /** @param list<HasAttribute> $attributes */
    public function allowPivotAttributes(array $attributes): static
    {
        $this->pivotAttributes = AttributeInput::pivotAttributes($attributes);

        return $this;
    }

    /** @return array<string, HasAttribute> */
    public function getPivotAttributes(): array
    {
        return $this->pivotAttributes;
    }

    /** @internal */
    public function forChild(Resource $childResource): static
    {
        $registration = clone $this;
        $registration->childResource = $childResource;

        return $registration;
    }

    /** A class name resolves to the resource of that class registered on the panel. */
    public function getParentResource(?Panel $panel = null): Resource
    {
        if ($this->parentResource instanceof Resource) {
            return $this->parentResource;
        }

        return ($panel ?? $this->childResource?->resolvePagePanel() ?? Panel::fromRequest(request()))->getResource($this->parentResource);
    }

    public function getChildResource(): Resource
    {
        return $this->childResource ?? throw new LogicException('Set the parent registration on a resource first.');
    }

    /** @return HasMany<Model, Model> | BelongsToMany<Model, Model> */
    public function getRelationship(Model $parentRecord): HasMany | BelongsToMany
    {
        $name = $this->getRelationshipName();
        $model = $this->getChildResource()->getModel();
        $method = method_exists($parentRecord, $name) ? new ReflectionMethod($parentRecord, $name) : null;
        $type = $method?->getReturnType();

        if (! $method?->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() !== 0
            || ! $type instanceof ReflectionNamedType || (! is_a($type->getName(), HasMany::class, true) && ! is_a($type->getName(), BelongsToMany::class, true))) {
            throw new LogicException("Declare a has-many or many-to-many return type on [{$name}].");
        }

        $relationship = $parentRecord->{$name}();

        if ((! $relationship instanceof HasMany && ! $relationship instanceof BelongsToMany) || $relationship instanceof MorphToMany || $relationship->getRelated()::class !== $model) {
            throw new LogicException("The [{$name}] relationship on [{$parentRecord->getTable()}] must be a has-many or many-to-many relationship to [{$model}].");
        }

        if ($this->pivotAttributes !== []) {
            AttributeInput::pivotRelationship($relationship, array_map(strval(...), array_keys($this->pivotAttributes)));
        }

        return $relationship;
    }

    /**
     * Reads the pivot values the caller may view from each record's link to the parent. A record with several links shows the first by pivot key.
     *
     * @param  array<int | string>  $keys
     * @param  bool  $useWritePdo  Whether to read from the write connection, as right after a save.
     * @return array<int | string, array<string, mixed>>
     *
     * @internal
     */
    public function getPivotValues(Model $parentRecord, array $keys, bool $useWritePdo = false): array
    {
        $names = array_map(strval(...), array_keys(array_filter($this->pivotAttributes, static fn (HasAttribute $case): bool => $case->getAttribute()->getViewAuthorizationResponse($parentRecord)->allowed())));

        if (($names === []) || ($keys === [])) {
            return [];
        }

        $relationship = AttributeInput::pivotRelationship($this->getRelationship($parentRecord), $names);
        $relatedKey = $relationship->getRelated()->getQualifiedKeyName();
        $pivotKey = $relationship->newPivot()->getKeyName();
        // @phpstan-ignore filament.directQuery (The child records are already scoped. This only reads their links to the parent, through the relationship's pivot constraints.)
        $links = $relationship->getQuery()->withoutGlobalScope(SoftDeletingScope::class)->toBase()->reorder()
            ->whereIn($relatedKey, $keys)
            ->select([$relatedKey . ' as filament_record_key', ...array_map(static fn (string $name): string => "{$relationship->getTable()}.{$name} as {$name}", $names)]);

        if ($relationship->hasPivotColumn($pivotKey)) {
            $links->orderBy($relationship->qualifyPivotColumn($pivotKey));
        }

        // The parent's connection may differ from the child's, so the write connection must be chosen on this query.
        if ($useWritePdo) {
            $links->useWritePdo();
        }

        $values = [];

        foreach ($links->get() as $link) {
            $attributes = (array) $link;
            $key = $attributes['filament_record_key'];
            unset($attributes['filament_record_key']);

            if ((! is_int($key) && ! is_string($key)) || isset($values[$key])) {
                continue;
            }

            // Cast each value through the pivot model, including a custom `using()` pivot.
            $pivot = $relationship->newExistingPivot($attributes);

            foreach ($names as $name) {
                $values[$key][$name] = $pivot->getAttributeValue($name);
            }
        }

        return $values;
    }

    public function getRelationshipName(): string
    {
        $child = $this->getChildResource();

        // A data source has no model, so its name stands in for the relationship.
        return $this->relationshipName ?? Str::camel($child->getSource() === null ? Str::pluralStudly(class_basename($child->getModel())) : $child->getSlug());
    }

    public function getInverseRelationshipName(?Panel $panel = null): string
    {
        if ($this->inverseRelationshipName !== null) {
            return $this->inverseRelationshipName;
        }

        $name = Str::camel(class_basename($this->getParentResource($panel)->getModel()));
        $child = $this->getChildResource();

        if ($child->getSource() !== null) {
            return $name;
        }

        $model = $child->getModel();

        return (! method_exists($model, $name)) && method_exists($model, Str::plural($name)) ? Str::plural($name) : $name;
    }

    public function getParentRouteParameterName(?Panel $panel = null): string
    {
        return Str::snake(Str::singular($this->getInverseRelationshipName($panel)));
    }

    /** @internal */
    public function hasPageName(): bool
    {
        return $this->pageName !== null;
    }

    public function getPageName(): string
    {
        return $this->pageName ?? Str::kebab($this->getRelationshipName());
    }
}

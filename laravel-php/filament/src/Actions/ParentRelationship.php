<?php

namespace Filament\Actions;

use Closure;
use Filament\Auth\ModelAuthorization;
use Filament\Context;
use Filament\Panel;
use Filament\Resources\Pages\Page;
use Filament\Resources\ParentResourceRegistration;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use LogicException;

/** @internal */
class ParentRelationship
{
    /** @param HasMany<Model, Model> | BelongsToMany<Model, Model> | Closure | null $relationship */
    public function __construct(
        public readonly ?ParentResourceRegistration $registration = null,
        private readonly int | string | null $key = null,
        private readonly HasMany | BelongsToMany | Closure | null $relationship = null,
    ) {}

    public function bind(Context $context, Action $action): self
    {
        if (! $this->relationship instanceof Closure) {
            return $this;
        }

        $relation = $context->evaluate($this->relationship, $action);

        if (! $relation instanceof HasMany && ! $relation instanceof BelongsToMany) {
            throw new LogicException('Return a has-many or many-to-many relationship.');
        }

        return app(self::class, ['relationship' => $relation]);
    }

    public function relatedModel(): ?Model
    {
        return $this->relationship instanceof HasMany || $this->relationship instanceof BelongsToMany ? $this->relationship->getRelated() : null;
    }

    /** @return array{string, string, string, string} */
    public function identity(Resource $child): array
    {
        $parent = $this->resolve($child)->getParent();

        return [$this->registration?->getParentResource()->getSlug() ?? '', $parent::class, (string) self::key($parent), $this->registration?->getRelationshipName() ?? ''];
    }

    private static function key(Model $parent): int | string
    {
        $key = $parent->getKey();

        return is_int($key) || is_string($key) ? $key : throw new ModelNotFoundException;
    }

    /** @return HasMany<Model, Model> | BelongsToMany<Model, Model> */
    public function resolve(Resource | ActionRecords $child, bool $lock = false): HasMany | BelongsToMany
    {
        $request = request();

        if ($this->registration === null) {
            $relation = $this->relationship;

            if ((! $relation instanceof HasMany && ! $relation instanceof BelongsToMany) || $relation instanceof MorphToMany || $relation->getRelated()::class !== $child->getModel()) {
                throw new LogicException('Use a has-many or many-to-many relationship to the action model.');
            }

            $parent = $relation->getParent();
            $query = app(Context::class, ['request' => $request])->newQuery($parent);
            $fresh = ActionRecords::find($query, self::key($parent), $lock);
            ModelAuthorization::inspect('view', $fresh, null)->authorize();
            $column = $relation instanceof HasMany ? $relation->getLocalKeyName() : $relation->getParentKeyName();

            if (! $parent->exists || $fresh->getAttribute($column) !== $parent->getAttribute($column) || $relation->getRelated()->getConnection() !== $fresh->getConnection()) {
                throw new ModelNotFoundException;
            }

            return $relation;
        }

        $panel = $request->route('filamentPanel') === null ? null : Panel::fromRequest($request);
        $resource = $this->registration->getParentResource($panel);
        $registered = $child instanceof ActionRecords ? $child->resource : $child;

        if ($panel && (! $panel->hasRegisteredResource($resource) || $registered === null || ! $panel->hasRegisteredResource($registered))) {
            throw new ModelNotFoundException;
        }

        $resource->authorizeViewAny();

        if ($this->key === null) {
            $slug = $request->route('filamentPage');
            $page = is_string($slug) ? $panel?->getPage($slug) : null;
            $routeKey = $request->route('record');

            if (! $page instanceof Page || $page->getResource() !== $resource || ! is_string($routeKey)) {
                throw new ModelNotFoundException;
            }

            $parent = $resource->resolveRecordRouteBinding($routeKey) ?? throw new ModelNotFoundException;
        }

        if (! isset($parent) || $lock) {
            $key = $this->key ?? self::key($parent);
            $parent = $resource->resolveActionRecord($key, $resource->scopedQuery(), $lock);
        }

        $resource->authorizeView($parent);
        $relation = $this->registration->getRelationship($parent);

        if ($relation->getParent() !== $parent || $relation->getRelated()->getConnection() !== $parent->getConnection()) {
            throw new LogicException('Use a has-many or many-to-many relationship to the action model on the same connection.');
        }

        return $relation;
    }

    // A table that lists each link separately identifies the row's link to the parent by its pivot key.
    public static function keepLink(Model $row, Model $fresh): void
    {
        $link = $row->getRawOriginal('filament_link_key');

        if (is_int($link) || is_string($link)) {
            $fresh->setRawAttributes([...$fresh->getAttributes(), 'filament_link_key' => $link], sync: true);
        }
    }

    /** @param HasMany<Model, Model> | BelongsToMany<Model, Model> $relationship */
    public static function refreshMember(Context $context, ActionRecords $child, mixed $key, HasMany | BelongsToMany $relationship): Model
    {
        if (! is_int($key) && ! is_string($key)) {
            throw new ModelNotFoundException;
        }

        $fresh = $child->resolveActionRecord($key, $child->scopedQuery(), lock: true);
        self::requireMember($context, $relationship, $fresh, lock: true);

        return $fresh;
    }

    /** @param HasMany<Model, Model> | BelongsToMany<Model, Model> $relation */
    public static function requireMember(Context $context, HasMany | BelongsToMany $relation, Model $record, bool $lock): void
    {
        $query = $context->scopeToTenant(clone $relation->getQuery());
        $column = $relation instanceof HasMany ? $relation->getQualifiedForeignKeyName() : $relation->getQualifiedForeignPivotKeyName();
        $key = $relation instanceof HasMany ? $relation->getParentKey() : $relation->getParent()->getAttribute($relation->getParentKeyName());

        if ($key === null || $query->getModel()->getConnection() !== $record->getConnection()) {
            throw new ModelNotFoundException;
        }

        // Keep both keys outside any `orWhere()` on the native relationship. Lock the pivot as well as the child.
        $query->withGlobalScope('filament_member', static fn (Builder $query) => $query->where($column, $key)->whereKey($record->getKey()));

        if ($lock) {
            $query->lockForUpdate();
        }
        $query->firstOrFail([$record->getQualifiedKeyName()]);
    }
}

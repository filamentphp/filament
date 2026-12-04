<?php

namespace Filament\Resources\Resource\Concerns;

use Closure;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use LogicException;
use ReflectionMethod;
use Znck\Eloquent\Relations\BelongsToThrough;

/**
 * @template TModel of Model = Model
 */
trait BelongsToTenant
{
    // Security: Tenant query scoping is applied via global scopes registered
    // after tenant identification in middleware. Queries before identification
    // (early middleware, service providers) will NOT be scoped. Custom queries
    // outside the panel must be manually scoped. Laravel's `unique()` /
    // `exists()` validation rules bypass global scopes — use
    // `scopedUnique()` / `scopedExists()` instead. Filament does
    // not guarantee multi-tenant security; it is your
    // responsibility to implement correctly.

    protected static bool $isScopedToTenant = true;

    protected static ?string $tenantOwnershipRelationshipName = null;

    protected static ?string $tenantRelationshipName = null;

    /**
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function scopeEloquentQueryToTenant(Builder $query, ?Model $tenant): Builder
    {
        $tenant ??= Filament::getTenant();

        if ($query->getModel()::class === $tenant::class) {
            return $query->whereKey($tenant);
        }

        $tenantOwnershipRelationship = static::getTenantOwnershipRelationship($query->getModel());
        $tenantOwnershipRelationshipName = static::getTenantOwnershipRelationshipName();

        return match (true) {
            $tenantOwnershipRelationship instanceof MorphTo => $query->whereMorphedTo(
                $tenantOwnershipRelationshipName,
                $tenant,
            ),
            $tenantOwnershipRelationship instanceof BelongsTo => $query->whereBelongsTo(
                $tenant,
                $tenantOwnershipRelationshipName,
            ),
            default => $query->whereHas(
                $tenantOwnershipRelationshipName,
                fn (Builder $query) => $query->whereKey($tenant->getKey()),
            ),
        };
    }

    public static function isTenantSubscriptionRequired(Panel $panel): bool
    {
        return $panel->isTenantSubscriptionRequired();
    }

    public static function scopeToTenant(bool $condition = true): void
    {
        // Security: Disabling tenant scoping means this resource's queries
        // will not be filtered by tenant. All tenants' data will be
        // accessible. Only disable for shared / cross-tenant resources.

        static::$isScopedToTenant = $condition;
    }

    public static function isScopedToTenant(): bool
    {
        return static::$isScopedToTenant;
    }

    public static function getTenantOwnershipRelationshipName(): string
    {
        return static::$tenantOwnershipRelationshipName ?? Filament::getTenantOwnershipRelationshipName();
    }

    /** @internal */
    public static function getListBroadcastTenantRelationship(Panel $panel, Model $record): ?BelongsTo
    {
        // A worker has no current panel or tenant. Only infer ownership for
        // the built-in resource scope and an unambiguous foreign key.
        if ($record::class === $panel->getTenantModel()) {
            return null;
        }

        foreach (['registerTenancyModelGlobalScope', 'scopeEloquentQueryToTenant', 'getTenantOwnershipRelationship', 'getTenantOwnershipRelationshipName'] as $method) {
            if ((new ReflectionMethod(static::class, $method))->getDeclaringClass()->getName() !== self::class) {
                return null;
            }
        }

        $relationshipName = static::$tenantOwnershipRelationshipName ?? $panel->getTenantOwnershipRelationshipName();

        if ($record->hasAttribute($relationshipName) || (! $record->isRelation($relationshipName))) {
            return null;
        }

        $relationship = Relation::noConstraints(static fn () => $record->{$relationshipName}());

        if ((! $relationship instanceof BelongsTo) || ($relationship instanceof MorphTo)) {
            return null;
        }

        $related = $relationship->getRelated();

        return (($related::class === $panel->getTenantModel()) && ($related->getKeyName() === $relationship->getOwnerKeyName())) ? $relationship : null;
    }

    public static function getTenantOwnershipRelationship(Model $record): Relation
    {
        $relationshipName = static::getTenantOwnershipRelationshipName();

        if ($record->hasAttribute($relationshipName) || (! $record->isRelation($relationshipName))) {
            $resourceClass = static::class;
            $recordClass = $record::class;

            throw new LogicException("The model [{$recordClass}] does not have a relationship named [{$relationshipName}]. You can change the relationship being used by passing it to the [ownershipRelationship] argument of the [tenant()] method in configuration. You can change the relationship being used per-resource by setting it as the [\$tenantOwnershipRelationshipName] static property on the [{$resourceClass}] resource class.");
        }

        return $record->{$relationshipName}();
    }

    public static function getTenantRelationshipName(): string
    {
        return static::$tenantRelationshipName ?? (string) str(static::getModel())
            ->classBasename()
            ->pluralStudly()
            ->camel();
    }

    public static function getTenantRelationship(Model $tenant): Relation
    {
        $relationshipName = static::getTenantRelationshipName();

        if ($tenant->hasAttribute($relationshipName) || (! $tenant->isRelation($relationshipName))) {
            $resourceClass = static::class;
            $tenantClass = $tenant::class;

            throw new LogicException("The model [{$tenantClass}] does not have a relationship named [{$relationshipName}]. You can change the relationship being used by setting it as the [\$tenantRelationshipName] static property on the [{$resourceClass}] resource class.");
        }

        return $tenant->{$relationshipName}();
    }

    public static function registerTenancyModelGlobalScope(Panel $panel): void
    {
        if (! static::isScopedToTenant()) {
            return;
        }

        $model = static::getModel();

        if (! class_exists($model)) {
            return;
        }

        if ($model::hasGlobalScope($panel->getTenancyScopeName())) {
            return;
        }

        $model::addGlobalScope($panel->getTenancyScopeName(), static::getTenancyModelGlobalScope($panel));
    }

    /**
     * @internal Override `scopeEloquentQueryToTenant()` to customize tenant query scoping instead.
     *
     * @return Closure(Builder<TModel>): void
     */
    protected static function getTenancyModelGlobalScope(Panel $panel): Closure
    {
        return function (Builder $query) use ($panel): void {
            if (Filament::getCurrentPanel() !== $panel) {
                return;
            }

            $tenant = Filament::getTenant();

            if (! $tenant) {
                return;
            }

            static::scopeEloquentQueryToTenant($query, $tenant);
        };
    }

    public static function observeTenancyModelCreation(Panel $panel): void
    {
        if (! static::isScopedToTenant()) {
            return;
        }

        $model = static::getModel();

        if (! class_exists($model)) {
            return;
        }

        $model::creating(function (Model $record) use ($panel): void {
            if (Filament::getCurrentPanel() !== $panel) {
                return;
            }

            $tenant = Filament::getTenant();

            if (! $tenant) {
                return;
            }

            $relationship = static::getTenantOwnershipRelationship($record);

            if ($relationship instanceof BelongsTo) {
                $relationship->associate($tenant);
            }
        });

        $model::created(function (Model $record) use ($panel): void {
            if (Filament::getCurrentPanel() !== $panel) {
                return;
            }

            $tenant = Filament::getTenant();

            if (! $tenant) {
                return;
            }

            $relationship = static::getTenantOwnershipRelationship($record);

            if (
                ($relationship instanceof BelongsTo) ||
                ($relationship instanceof BelongsToThrough) ||
                ($relationship instanceof HasOneOrManyThrough)
            ) {
                return;
            }

            if ($relationship instanceof BelongsToMany) {
                $relationship->syncWithoutDetaching([$tenant]);

                return;
            }

            $relationship->save($tenant); /** @phpstan-ignore-line */
        });
    }
}

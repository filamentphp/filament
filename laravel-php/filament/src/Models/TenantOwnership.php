<?php

namespace Filament\Models;

use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use LogicException;

/** @internal */
class TenantOwnership
{
    public function __construct(
        private readonly Model $tenant,
        private readonly string $name,
    ) {}

    /** @param Builder<Model> $query */
    public function scope(Builder $query): void
    {
        $record = $query->getModel();

        if ($record::class === $this->tenant::class) {
            $query->where($query->qualifyColumn($record->getKeyName()), $this->tenant->getKey());

            return;
        }

        $relationship = $this->relationship($record->newInstance());

        if ($relationship instanceof MorphTo) {
            $query->where($query->qualifyColumn($relationship->getMorphType()), $this->tenant->getMorphClass());
        }

        if ($relationship instanceof BelongsTo) {
            $key = $relationship->getOwnerKeyName() ?: $this->tenant->getKeyName();
            $value = $this->tenant->getAttribute($key);
            abort_if($value === null, 404);
            $query->where($query->qualifyColumn($relationship->getForeignKeyName()), $value);

            return;
        }

        $matches = function (Builder $related): void {
            if (request()->attributes->has('filament.tenant')) {
                // @phpstan-ignore filament.directQuery (Match the explicit tenant key below, not the request's tenant.)
                $related->withoutGlobalScope(Panel::fromRequest(request())->getTenancyScopeName());
            }

            $related->whereKey($this->tenant->getKey());
        };
        $key = $query->qualifyColumn($record->getKeyName());

        // `whereHas()` correlates against the model's table, even when the outer query aliases it.
        if ($key !== $record->getQualifiedKeyName()) {
            // @phpstan-ignore filament.directQuery (The subquery applies ownership itself and must not re-enter this scope.)
            $subquery = $record->newModelQuery();
            // @phpstan-ignore filament.directQuery (Match the specified tenant in the unaliased subquery.)
            $query->whereIn($key, $subquery->whereHas($this->name, $matches)->select($record->getQualifiedKeyName()));

            return;
        }

        // @phpstan-ignore filament.directQuery (This relationship matches the specified tenant's key.)
        $query->whereHas($this->name, $matches);
    }

    public function ownsColumn(Model $record, string $column): bool
    {
        if ($record::class === $this->tenant::class) {
            return strcasecmp($column, $record->getKeyName()) === 0;
        }

        $relationship = $this->relationship($record->newInstance());

        return ($relationship instanceof BelongsTo && strcasecmp($column, $relationship->getForeignKeyName()) === 0)
            || ($relationship instanceof MorphTo && strcasecmp($column, $relationship->getMorphType()) === 0);
    }

    public function check(Model $record, bool $lock = false): void
    {
        // @phpstan-ignore filament.directQuery (Check this record against the explicit ownership rule below, not the model default.)
        $query = $record->newModelQuery()->whereKey($record->getKey());
        $this->scope($query);

        if ($lock) {
            $query->lockForUpdate();
        }

        abort_if($query->toBase()->first([$record->getKeyName()]) === null, 404);
    }

    public function associate(Model $record): void
    {
        if ($record::class === $this->tenant::class) {
            abort_unless($record->is($this->tenant), 404);

            return;
        }

        $relationship = Relation::noConstraints(fn (): Relation => $this->relationship($record));

        if ($relationship instanceof BelongsTo) {
            $relationship->associate($this->tenant);
        }
    }

    public function attach(Model $record): void
    {
        $relationship = $this->relationship($record);

        if ($relationship instanceof BelongsToMany) {
            $relationship->syncWithoutDetaching([$this->tenant]);
        } elseif ($relationship instanceof HasOneOrMany) {
            $relationship->save($this->tenant);
        }
    }

    /** @return Relation<*, *, *> */
    private function relationship(Model $record): Relation
    {
        $name = $this->name;
        $relationship = $record->isRelation($name) ? $record->{$name}() : null;

        if (! $relationship instanceof Relation || (! $relationship instanceof MorphTo && $relationship->getRelated()::class !== $this->tenant::class)) {
            throw new LogicException("The [{$name}] relationship on [{$record->getTable()}] must refer to the panel's tenant model.");
        }

        return $relationship;
    }
}

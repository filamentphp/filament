<?php

namespace Filament\Actions\Imports;

use Filament\Context;
use Filament\Forms\Components\Select;
use Filament\Persistence\SaveRejectedException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Arr;
use LogicException;

/** @internal Reuse the select's scoped option query, including relationship filters and custom keys. */
class ImportRelationship extends Select
{
    /**
     * @param  BelongsTo<Model, Model> | BelongsToMany<Model, Model>  $relationship
     * @return Collection<int, Model> | null
     */
    public function resolveRecords(Context $context, BelongsTo | BelongsToMany $relationship, mixed $state, mixed $resolveUsing): ?Collection
    {
        if ($relationship->getRelated()->getConnection() !== $relationship->getParent()->getConnection()) {
            throw new LogicException('An import must resolve all relationships on the same database connection.');
        }

        [$query, $key] = $this->optionSource($context, null, true, $relationship);
        $query->lockForUpdate();
        $multiple = $relationship instanceof BelongsToMany;
        $values = collect(Arr::wrap($state))->filter(filled(...))->uniqueStrict();
        $records = new Collection;

        if ($resolveUsing instanceof Model || $resolveUsing instanceof Collection) {
            $candidates = $resolveUsing instanceof Model ? [$resolveUsing] : $resolveUsing;

            // A callback can return an unscoped or modified model. Re-read each candidate through the relationship.
            foreach ($candidates as $candidate) {
                if (! $candidate->exists || $candidate::class !== $query->getModel()::class) {
                    return null;
                }

                $record = (clone $query)->withGlobalScope('filament_import_key', static fn (Builder $query) => $query->whereKey($candidate->getKey()))->first();

                if (! $record instanceof Model || $record->getRawOriginal($key) === null) {
                    return null;
                }

                $records->push($record);
            }

            return $records->count() >= $values->count() ? $records->unique() : null;
        }

        if ($values->isEmpty()) {
            return $records;
        }

        if (! is_array($resolveUsing) && ! is_string($resolveUsing)) {
            return null;
        }

        $columns = array_filter(Arr::wrap($resolveUsing), is_string(...));

        if ($columns === [] || $columns !== Arr::wrap($resolveUsing) || array_any($columns, blank(...))) {
            return null;
        }

        // Let the database compare each distinct input. Several records matching one value do not cover another.
        foreach ($values as $value) {
            if (! is_scalar($value)) {
                return null;
            }

            $lookup = (clone $query)->withGlobalScope('filament_import_lookup', static function (Builder $query) use ($columns, $value): void {
                $query->where(static function (Builder $query) use ($columns, $value): void {
                    foreach ($columns as $column) {
                        $query->orWhere($query->qualifyColumn($column), $value);
                    }
                });
            });

            if (! $multiple) {
                $lookup->limit(1);
            }

            $matches = $lookup->get();

            if ($matches->isEmpty()) {
                return null;
            }

            foreach ($matches as $record) {
                if ($record->getRawOriginal($key) === null) {
                    return null;
                }

                $records->push($record);
            }
        }

        return $records->unique();
    }

    /**
     * @param  BelongsToMany<Model, Model>  $relationship
     * @param  Collection<int, Model>  $records
     */
    public function appendRecords(BelongsToMany $relationship, Collection $records): void
    {
        foreach ($relationship->newPivotQuery()->wheres as $where) {
            if (is_array($where) && ($where['boolean'] ?? null) === 'or') {
                throw new LogicException('Group `orWherePivot()` conditions inside `wherePivot()` to restrict writes to the parent.');
            }
        }

        foreach ($records as $record) {
            $key = $record->getRawOriginal($relationship->getRelatedKeyName());

            if ($key === null) {
                throw new SaveRejectedException('The related record has no key.');
            }

            // Native sync compares keys loosely. Use database equality without rewriting existing pivot data.
            if (! $relationship->newPivotStatementForId($key)->exists()) {
                $relationship->attach($key);
            }
        }

        $relationship->getParent()->unsetRelation($relationship->getRelationName());
    }
}

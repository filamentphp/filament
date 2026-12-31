<?php

namespace Filament\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @internal */
class ChangeRelationship
{
    /**
     * @param  BelongsToMany<Model, Model> | HasMany<Model, Model>  $relationship
     * @param  array<string, mixed>  $pivotData
     */
    public function __invoke(BelongsToMany | HasMany $relationship, Model $record, int | string $key, bool $linking, array $pivotData): bool
    {
        if ($relationship instanceof HasMany) {
            $record->setAttribute($relationship->getForeignKeyName(), $linking ? $relationship->getParentKey() : null);

            return $record->save();
        }

        if ($linking) {
            // `attach()` returns void. Count only links visible through the original relationship.
            $links = (clone $relationship->getQuery())->where($relationship->getQualifiedRelatedKeyName(), $key);
            $before = $links->count();
            $relationship->attach($key, $pivotData);

            return $links->count() === $before + 1;
        }

        $pivotKey = $record->getRawOriginal('filament_pivot_key');

        if ($pivotKey !== null) {
            $relationship->wherePivot('id', $pivotKey);
        }

        return $relationship->detach($record) === 1;
    }
}

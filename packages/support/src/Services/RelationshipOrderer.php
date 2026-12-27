<?php

namespace Filament\Support\Services;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use Znck\Eloquent\Relations\BelongsToThrough;

use function Filament\Support\is_database_driver_supported;

/**
 * @internal Do not use this class outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
 */
class RelationshipOrderer
{
    public function orderQuery(EloquentBuilder $query, string $relationshipName, string $column, string $direction): EloquentBuilder
    {
        $orderByRelationMethod = 'orderByRelation';

        if (
            (! is_database_driver_supported($query->getConnection())) &&
            method_exists($query, $orderByRelationMethod)
        ) {
            $query->{$orderByRelationMethod}($relationshipName, $column, $direction);

            return $query;
        }

        return $query->orderBy(
            $this->buildSubquery($query, $relationshipName, $column),
            $direction,
        );
    }

    public function buildSubquery(EloquentBuilder $query, string $relationshipName, string $column): Builder
    {
        $relationshipChain = $this->buildRelationshipChain($query->getModel(), $relationshipName);
        $subquery = null;

        foreach (array_reverse($relationshipChain, preserve_keys: true) as $index => $relationship) {
            $relationshipQuery = $relationship->getQuery();
            $relatedQuery = (clone $relationshipQuery)->setQuery(
                $relationshipQuery->getQuery()->newQuery()->from($relationship->getRelated()->getTable()),
            );
            $columns = $subquery
                ? ['filament_ordering_value' => $subquery]
                : [$relationship->getRelated()->qualifyColumn($column)];

            $relatedQuery = $relationship->getRelationExistenceQuery(
                $relatedQuery,
                $index ? $relationshipChain[$index - 1]->getQuery() : $query,
                $columns,
            );

            // Through relationships already recreate their leading joins in the existence query.
            $throughJoinCount = match (true) {
                $relationship instanceof HasOneThrough => 1,
                $relationship instanceof BelongsToThrough => count($relationship->getThroughParents()),
                default => 0,
            };
            $relationshipJoins = array_slice($relationshipQuery->getQuery()->joins ?? [], $throughJoinCount);
            $relatedQuery->getQuery()->joins = [...($relatedQuery->getQuery()->joins ?? []), ...$relationshipJoins];
            $relatedQuery->getQuery()->addBinding($relationshipQuery->getQuery()->getRawBindings()['join'], 'join');

            // Group relationship predicates so an `orWhere()` cannot bypass parent correlation.
            $relatedQuery->where(static fn (EloquentBuilder $query) => $query->mergeConstraintsFrom($relationshipQuery));
            $relatedQuery->withoutGlobalScopes($relationshipQuery->removedScopes());

            // `mergeConstraintsFrom()` does not preserve relationship record-selection ordering.
            $relatedQuery->getQuery()->orders = $relationshipQuery->getQuery()->orders;
            $relatedQuery->getQuery()->setBindings($relationshipQuery->getQuery()->getRawBindings()['order'], 'order');

            // Global scopes are applied by `toBase()` and may add columns, such as with `withCount()`, so only the ordering value is selected afterwards.
            // The column is qualified again, since a relationship to the same table aliases it in the existence query.
            $subquery = $relatedQuery->limit(1)->toBase()->select($subquery ? $columns : [$relatedQuery->qualifyColumn($column)]);
        }

        return $subquery;
    }

    /**
     * @return array<Relation>
     */
    protected function buildRelationshipChain(Model $baseModel, string $relationshipPath): array
    {
        $relationshipSegments = explode('.', $relationshipPath);
        $currentModel = $baseModel;
        $chain = [];

        foreach ($relationshipSegments as $relationshipSegment) {
            $relationship = Relation::noConstraints(static fn () => $currentModel->{$relationshipSegment}());

            $this->validateRelationshipType($relationship);

            $chain[] = $relationship;

            $currentModel = $relationship->getRelated();
        }

        return $chain;
    }

    protected function validateRelationshipType(Relation $relationship): void
    {
        if ($relationship instanceof BelongsTo || $relationship instanceof HasOne || $relationship instanceof MorphOne || $relationship instanceof BelongsToThrough || $relationship instanceof HasOneThrough) {
            return;
        }

        throw new InvalidArgumentException(
            'Nested sorting only supports [BelongsTo], [HasOne], [MorphOne], [BelongsToThrough], and [HasOneThrough] relationships, [' . $relationship::class . '] found.',
        );
    }
}

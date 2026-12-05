<?php

namespace Filament\Support\Services;

use Closure;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LogicException;

class RelationshipJoiner
{
    /**
     * @return array<JoinClause>
     */
    public function getLeftJoinsForRelationship(Builder $query, string $relationship): array
    {
        /** @phpstan-ignore-next-line */
        $query->leftJoinRelationship($relationship);

        return $query->toBase()->joins;
    }

    /**
     * @template TRelationship
     *
     * @param  Closure(): TRelationship  $getRelationship
     * @return TRelationship
     */
    public function getRelationshipWithoutConstraints(Closure $getRelationship): mixed
    {
        // The relationship is not created inside `Relation::noConstraints()`, since that would also
        // remove the constraints of any other relationship used while creating it, for example to
        // scope its query by the records related to the current user. Instead, only the constraints
        // that the relationship added to its own query are removed afterwards.
        $relationship = $getRelationship();

        if (! ($relationship instanceof Relation)) {
            return $relationship;
        }

        // One-of-many relationships add their constraints to a sub-query that is already joined.
        if (method_exists($relationship, 'isOneOfMany') && $relationship->isOneOfMany()) {
            return Relation::noConstraints($getRelationship);
        }

        // A relationship adds its constraints when it is created, before any other "where" clauses,
        // so adding them again to a copy with no "where" clauses identifies them.
        $constraints = clone $relationship;
        $constraints->getBaseQuery()->wheres = [];
        $constraints->getBaseQuery()->setBindings([], 'where');
        $constraints->addConstraints();

        $constraintWheres = $constraints->getBaseQuery()->wheres;
        $constraintBindings = $constraints->getBaseQuery()->getRawBindings()['where'];

        $query = $relationship->getBaseQuery();
        $whereBindings = $query->getRawBindings()['where'];

        if (
            (array_slice($query->wheres, 0, count($constraintWheres)) != $constraintWheres) ||
            (array_slice($whereBindings, 0, count($constraintBindings)) != $constraintBindings)
        ) {
            // The relationship's query was rebuilt after it was created, so its constraints cannot be identified.
            return Relation::noConstraints($getRelationship);
        }

        $query->wheres = array_slice($query->wheres, count($constraintWheres));
        $query->setBindings(array_slice($whereBindings, count($constraintBindings)), 'where');

        return $relationship;
    }

    /**
     * Restricts a relationship query to the records that are also returned by a query that a
     * `modifyQueryUsing()` callback returned instead of modifying the one it received.
     */
    public function scopeQueryToModifiedQuery(Builder $query, mixed $modifiedQuery): void
    {
        if ((! ($modifiedQuery instanceof Builder)) || ($modifiedQuery === $query)) {
            return;
        }

        $qualifiedKeyName = $query->getModel()->getQualifiedKeyName();

        // The keys are fetched instead of using a sub-query, since some databases do not
        // allow an update or delete query to select from the table that it modifies.
        $query->whereKey(
            $modifiedQuery->clone()
                ->whereKey($query->clone()->pluck($qualifiedKeyName))
                ->pluck($qualifiedKeyName),
        );
    }

    public function prepareQueryForNoConstraints(Relation $relationship): Builder
    {
        $relationshipQuery = $relationship->getQuery();

        // By default, `BelongsToMany` relationships use an inner join to scope the results to only
        // those that are attached in the pivot table. We need to change this to a left join so
        // that we can still get results when the relationship is not attached to the record.
        if ($relationship instanceof BelongsToMany) {
            /** @var ?JoinClause $firstRelationshipJoinClause */
            $firstRelationshipJoinClause = $relationshipQuery->getQuery()->joins[0] ?? null;

            if ($firstRelationshipJoinClause) {
                // Any "where" clauses that are scoped to the pivot table need to be moved to the join.
                // It's expected that any scopes that don't apply to the pivot table do not have
                // a `column` attribute set.
                $relationshipQueryPivotWheres = Arr::where(
                    $relationshipQuery->getQuery()->wheres,
                    function (array $where) use ($relationship): bool {
                        if (! is_string($where['column'] ?? null)) {
                            return false;
                        }

                        return Str::startsWith($where['column'], "{$relationship->getTable()}.");
                    },
                );

                $query = $relationshipQuery->getQuery();

                if (array_sum(array_map($this->countWhereBindings(...), $relationshipQueryPivotWheres))) {
                    /** @var string | ExpressionContract $firstRelationshipJoinTable */
                    $firstRelationshipJoinTable = $firstRelationshipJoinClause->table;

                    // A derived first join can have table bindings absent from its `JoinClause`.
                    if (! is_string($firstRelationshipJoinTable)) {
                        throw new LogicException('Unable to preserve relationship query bindings.');
                    }

                    $whereBindings = $query->getRawBindings()['where'];
                    $remainingWhereBindings = [];
                    $pivotBindings = [];

                    foreach ($query->wheres as $whereIndex => $where) {
                        $bindingCount = $this->countWhereBindings($where);

                        if ($bindingCount > count($whereBindings)) {
                            throw new LogicException('Unable to preserve relationship query bindings.');
                        }

                        $bindings = array_splice($whereBindings, 0, $bindingCount);

                        if (array_key_exists($whereIndex, $relationshipQueryPivotWheres)) {
                            array_push($pivotBindings, ...$bindings);
                        } else {
                            array_push($remainingWhereBindings, ...$bindings);
                        }
                    }

                    if (count($whereBindings)) {
                        throw new LogicException('Unable to preserve relationship query bindings.');
                    }

                    $joinBindings = $query->getRawBindings()['join'];
                    array_splice($joinBindings, count($firstRelationshipJoinClause->getBindings()), 0, $pivotBindings);

                    $firstRelationshipJoinClause->addBinding($pivotBindings, 'where');
                    $query->setBindings($joinBindings, 'join');
                    $query->setBindings($remainingWhereBindings, 'where');
                }

                $firstRelationshipJoinClause->type = 'left';
                $firstRelationshipJoinClause->wheres = array_merge(
                    $firstRelationshipJoinClause->wheres,
                    $relationshipQueryPivotWheres,
                );

                $relationshipQuery->getQuery()->wheres = Arr::except(
                    $relationshipQuery->getQuery()->wheres,
                    array_keys($relationshipQueryPivotWheres),
                );
            }

            $relationshipQuery->distinct();

            $orderColumns = [];

            /** @phpstan-ignore-next-line */
            foreach (($relationshipQuery->getQuery()->orders ?? []) as $order) {
                // Regular orders: { column: string, direction: 'asc' | 'desc' }
                // Sub-query orders: { column: Illuminate\Database\Query\Expression, direction: 'asc' | 'desc' }
                // Raw orders: { type: 'Raw', sql: string }
                if (! array_key_exists('column', $order) && ! array_key_exists('sql', $order)) {
                    continue;
                }

                if (array_key_exists('type', $order) && $order['type'] === 'Raw' && preg_match('/\b(asc|desc)\b/i', $order['sql'])) {
                    continue;
                }

                $columnValue = $order['column'] ?? new Expression($order['sql']);

                if (
                    $columnValue instanceof Expression
                    && str($columnValue->getValue($relationship->getGrammar()))->contains('?')
                ) {
                    // Heuristic to determine if the expression contains (a) binding(s), if so, as of
                    // yet we cannot reliably determine (which) bindings are used in the expression.
                    continue;
                }

                if (
                    str($columnValue instanceof Expression ? $columnValue->getValue($relationship->getGrammar()) : $columnValue)
                        ->startsWith("{$relationshipQuery->getModel()->getTable()}.")
                ) {
                    continue;
                }

                if (! in_array($columnValue, $orderColumns, strict: true)) {
                    $orderColumns[] = $columnValue;
                }
            }

            // The related table's columns are selected last, so that an order column with the
            // same name, such as the pivot table's `id`, does not replace them when hydrating.
            $relationshipQuery->select([
                ...$orderColumns,
                $relationshipQuery->getModel()->getTable() . '.*',
            ]);
        }

        return $relationshipQuery;
    }

    /**
     * @param  array<string, mixed>  $where
     */
    private function countWhereBindings(array $where): int
    {
        // Expressions can conceal compiled subquery bindings that are no longer stored per clause.
        foreach (Arr::flatten(Arr::except($where, ['query'])) as $value) {
            if ($value instanceof ExpressionContract) {
                throw new LogicException('Unable to preserve relationship query bindings.');
            }
        }

        return match ($where['type']) {
            'Basic' => 1,
            'In', 'NotIn' => count($where['values']),
            'between' => 2,
            'Null', 'NotNull', 'Column', 'betweenColumns', 'InRaw', 'NotInRaw' => 0,
            'Nested' => array_sum(array_map($this->countWhereBindings(...), $where['query']->wheres)),
            default => throw new LogicException('Unable to preserve relationship query bindings.'),
        };
    }
}

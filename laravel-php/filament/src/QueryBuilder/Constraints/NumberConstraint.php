<?php

namespace Filament\QueryBuilder\Constraints;

use Closure;
use Filament\QueryBuilder\Constraints\NumberConstraint\Operators\EqualsOperator;
use Filament\QueryBuilder\Constraints\NumberConstraint\Operators\IsBetweenOperator;
use Filament\QueryBuilder\Constraints\NumberConstraint\Operators\IsMaxOperator;
use Filament\QueryBuilder\Constraints\NumberConstraint\Operators\IsMinOperator;
use Filament\QueryBuilder\Constraints\Operators\IsFilledOperator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class NumberConstraint extends Constraint
{
    use Concerns\CanBeNullable;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isInteger = false;

    /** @var (Closure(bool=, ?string=): Builder<Model>) | null */
    protected ?Closure $relatedQuery = null;

    protected ?bool $canAggregate = null;

    protected function setUp(): void
    {
        $this->icon('query-builder::constraints.number');
        $this->operators([
            IsMinOperator::class,
            IsMaxOperator::class,
            IsBetweenOperator::class,
            EqualsOperator::class,
            IsFilledOperator::make()->castToString()->visible(static fn (NumberConstraint $constraint): bool => $constraint->isNullable()),
        ]);
    }

    public function integer(bool | Closure $condition = true): static
    {
        $this->isInteger = $condition;

        return $this;
    }

    public function isInteger(): bool
    {
        return (bool) $this->resolve($this->isInteger);
    }

    /**
     * Reads a related value or aggregate through the table's authorized, tenant-scoped subquery. An aggregate operation applies to a related attribute path.
     *
     * @param  (Closure(bool=, ?string=): Builder<Model>) | null  $query
     *
     * @internal
     */
    public function relatedQuery(?Closure $query): static
    {
        $this->relatedQuery = $query;
        $this->canAggregate = null;

        return $this;
    }

    /**
     * @return Builder<Model> | null
     *
     * @internal
     */
    public function getRelatedQuery(?string $aggregate = null): ?Builder
    {
        return $this->relatedQuery === null ? null : ($this->relatedQuery)(false, $aggregate);
    }

    /**
     * Whether rules can aggregate the related records of an attribute path, which reads several values per record.
     *
     * @internal
     */
    public function canAggregate(): bool
    {
        if ($this->canAggregate !== null) {
            return $this->canAggregate;
        }

        $query = $this->getRelatedQuery();

        // A to-one relationship's subquery is limited to its one related record.
        return $this->canAggregate = ($query !== null) && str_contains($this->getAttribute(), '.') && ! str_starts_with($this->getAttribute(), 'pivot.')
            && ($query->getQuery()->limit === null);
    }
}

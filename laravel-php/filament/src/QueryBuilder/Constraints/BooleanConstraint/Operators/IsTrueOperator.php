<?php

namespace Filament\QueryBuilder\Constraints\BooleanConstraint\Operators;

use Filament\Localization;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Illuminate\Database\Eloquent\Builder;

class IsTrueOperator extends Operator
{
    protected const bool ONLY_ADDS_WHERE_CLAUSES = true;

    protected function setUp(): void
    {
        $this->name('isTrue');
        $this->translationKey = 'filament-query-builder::query-builder.operators.boolean.is_true';
    }

    protected function getDefaultSummary(): string
    {
        return $this->translationKey === null ? parent::getDefaultSummary() : Localization::get($this->translationKey . ($this->isInverse() ? '.summary.inverse' : '.summary.direct'), [
            'attribute' => $this->getConstraint()->getAttributeLabel(),
        ]);
    }

    public function describe(): array
    {
        return ['value' => ! $this->isInverse()];
    }

    public function apply(Builder $query, string $qualifiedColumn): Builder
    {
        return $query->where($qualifiedColumn, ! $this->isInverse());
    }
}

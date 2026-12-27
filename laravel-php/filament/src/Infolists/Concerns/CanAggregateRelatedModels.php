<?php

namespace Filament\Infolists\Concerns;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Closure;
use Filament\Context;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use LogicException;

trait CanAggregateRelatedModels
{
    public function counts(string | Closure | null $relationships): static
    {
        return $this->aggregate('count', $relationships);
    }

    public function sum(string | Closure | null $relationship, string | Closure | null $column): static
    {
        return $this->aggregate('sum', $relationship, $column);
    }

    public function avg(string | Closure | null $relationship, string | Closure | null $column): static
    {
        return $this->aggregate('avg', $relationship, $column);
    }

    public function min(string | Closure | null $relationship, string | Closure | null $column): static
    {
        return $this->aggregate('min', $relationship, $column);
    }

    public function max(string | Closure | null $relationship, string | Closure | null $column): static
    {
        return $this->aggregate('max', $relationship, $column);
    }

    protected function aggregate(string $operation, string | Closure | null $relationship, string | Closure | null $column = null): static
    {
        return $this->state(static function (Context $context, self $component) use ($operation, $relationship, $column): int | float | string | null {
            $rows = $component->evaluate($relationship, $context->inside(''));

            if (is_string($rows)) {
                $subject = $context->getSubject();
                $rows = match (true) {
                    // Never lazy-load a relationship outside the scope the application authorized.
                    $subject instanceof Model => $subject->getRelations()[$rows] ?? null,
                    is_array($subject) => $subject[$rows] ?? null,
                    is_object($subject) => get_object_vars($subject)[$rows] ?? null,
                    default => null,
                };
            }

            if ($rows === null) {
                return null;
            }

            if (! is_array($rows) && ! ($rows instanceof Collection)) {
                throw new LogicException('A relationship summary requires an array or an eager collection of records.');
            }

            if ($operation === 'count') {
                return count($rows);
            }

            $column = $component->evaluate($column, $context->inside(''));

            if ($column === null) {
                return null;
            }

            if (! is_string($column) || blank($column)) {
                throw new LogicException('A relationship summary requires a column name.');
            }

            $result = null;
            $count = 0;

            foreach ($rows as $row) {
                // An accessor can query other relationships, even when this column wasn't selected.
                $attributes = match (true) {
                    $row instanceof Model => $row->getAttributes(),
                    is_object($row) => get_object_vars($row),
                    is_array($row) => $row,
                    default => [],
                };

                if (! array_key_exists($column, $attributes)) {
                    throw new LogicException("Missing relationship summary column [{$column}].");
                }

                $value = $attributes[$column];

                if ($value === null) {
                    continue;
                }

                if (! is_numeric($value) || ! is_finite((float) $value)) {
                    throw new LogicException("Relationship summary column [{$column}] must be numeric or null.");
                }

                $value = BigDecimal::of(match (true) {
                    (float) $value === 0.0 => 0,
                    is_float($value) => json_encode($value, JSON_THROW_ON_ERROR),
                    default => trim((string) $value),
                });
                $result = match ($operation) {
                    'min' => BigDecimal::min($result ?? $value, $value),
                    'max' => BigDecimal::max($result ?? $value, $value),
                    default => $result?->plus($value) ?? $value,
                };
                $count++;
            }

            if ($result === null) {
                return null;
            }

            if ($operation === 'avg') {
                try {
                    $result = $result->dividedByExact($count);
                } catch (RoundingNecessaryException) {
                    return $result->toFloat() / $count;
                }
            }

            // Keep decimal text if converting it to a native number would lose digits.
            $digits = (string) $result->strippedOfTrailingZeros();
            $number = filter_var($digits, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? $result->toFloat();

            return is_finite($number) && $result->isEqualTo(json_encode($number, JSON_THROW_ON_ERROR)) ? $number : $digits;
        });
    }
}

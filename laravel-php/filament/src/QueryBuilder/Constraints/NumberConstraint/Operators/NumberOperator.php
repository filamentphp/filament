<?php

namespace Filament\QueryBuilder\Constraints\NumberConstraint\Operators;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Localization;
use Filament\QueryBuilder\Constraints\NumberConstraint;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use LogicException;

/**
 * Compares a number, a related value or an aggregate of related records with the numbers a rule holds, at their full precision.
 */
abstract class NumberOperator extends Operator
{
    protected const bool ONLY_ADDS_WHERE_CLAUSES = true;

    protected const array AGGREGATES = ['sum' => 'sum', 'avg' => 'average', 'max' => 'max', 'min' => 'min'];

    /**
     * Each comparison with the number in a setting. Inverse rules use the opposite comparisons, and a list of several matches any of them.
     *
     * @return list<array{literal-string, string}>
     */
    abstract protected function getComparisons(): array;

    /** @return array<string, string> */
    abstract protected function getSummaryParameters(): array;

    protected function getDefaultSummary(): string
    {
        $attribute = $this->getConstraint()->getAttributeLabel();
        $aggregate = $this->getAggregate();

        if ($aggregate !== null) {
            $attribute = Localization::get('filament-query-builder::query-builder.operators.number.aggregates.' . self::AGGREGATES[$aggregate] . '.summary', ['attribute' => $attribute]);
        }

        if ($this->translationKey === null) {
            return $attribute . ' ' . Str::lcfirst($this->getLabel()) . ' ' . implode(' ', $this->getSummaryParameters());
        }

        return Localization::get($this->translationKey . ($this->isInverse() ? '.summary.inverse' : '.summary.direct'), [
            'attribute' => $attribute,
            ...$this->getSummaryParameters(),
        ]);
    }

    /** @internal */
    public function comparesRelated(): bool
    {
        return parent::comparesRelated() || ($this->modifyQueryUsing === null);
    }

    public function validatedSettings(array $input): array
    {
        $settings = parent::validatedSettings($input);
        $aggregate = $settings['aggregate'] ?? null;

        // Check the aggregate's access before the rule is accepted, not when it's applied.
        if (is_string($aggregate)) {
            $this->getNumberConstraint()->getRelatedQuery($aggregate);
        }

        return $settings;
    }

    public function apply(Builder $query, string $qualifiedColumn): Builder
    {
        $constraint = $this->getNumberConstraint();
        $grammar = $query->getQuery()->getGrammar();
        $related = $constraint->getRelatedQuery($this->getAggregate());

        if ($related === null) {
            /** @var literal-string $column Grammar-quoted identifier from the authorized constraint. */
            $column = $grammar->wrap($qualifiedColumn);
            [$sql, $bindings] = $this->condition($grammar, $column);
            $query->whereRaw($sql, $bindings);

            return $query;
        }

        // Without an aggregate, a rule on several related values matches when any of them does.
        if (($this->getAggregate() === null) && $constraint->canAggregate()) {
            /** @var literal-string $field Grammar-quoted identifier from the readable relationship. */
            $field = $grammar->wrap($related->qualifyColumn(Str::afterLast($constraint->getAttribute(), '.')));
            [$sql, $bindings] = $this->condition($grammar, $field);
            $related->whereRaw($sql, $bindings);
            $query->whereExists($related->toBase());

            return $query;
        }

        $scalar = $related->toBase();
        /** @var literal-string $subquery Compiled subquery with separate parameter bindings. */
        $subquery = $scalar->toSql();
        [$sql, $bindings] = $this->condition($grammar, "({$subquery})", $scalar->getBindings());
        $query->whereRaw($sql, $bindings);

        return $query;
    }

    /**
     * @param  literal-string  $value  A quoted column or compiled subquery, which appears once per comparison.
     * @param  list<mixed>  $bindings  The bindings of `$value`.
     * @return array{literal-string, list<mixed>}
     */
    private function condition(Grammar $grammar, string $value, array $bindings = []): array
    {
        $conditions = [];
        $parameters = [];

        foreach ($this->getComparisons() as [$operator, $setting]) {
            $number = $this->getNumber($setting);
            $conditions[] = "{$value} {$operator} " . static::parameter($grammar, $number);
            array_push($parameters, ...$bindings, ...[$number]);
        }

        return ['(' . implode($this->isInverse() ? ' or ' : ' and ', $conditions) . ')', $parameters];
    }

    /**
     * A placeholder that compares decimal text exactly, instead of as a rounded float or text. Numbers too large for the database's widest decimal compare as floats.
     *
     * @return literal-string
     */
    protected static function parameter(Grammar $grammar, int | string $number): string
    {
        if (is_int($number)) {
            return '?';
        }

        [$whole, $fraction] = explode('.', ltrim($number, '-') . '.', 3);
        $fits = static fn (int $wholeDigits, int $scale): bool => (strlen($whole) <= $wholeDigits) && (strlen($fraction) <= $scale);

        return match (true) {
            $grammar instanceof SQLiteGrammar => 'cast(? as real)',
            $grammar instanceof PostgresGrammar => 'cast(? as numeric)',
            $grammar instanceof MySqlGrammar && $fits(35, 30) => 'cast(? as decimal(65, 30))',
            $grammar instanceof SqlServerGrammar && $fits(19, 19) => 'cast(? as decimal(38, 19))',
            $grammar instanceof SqlServerGrammar => 'cast(? as float)',
            default => '?',
        };
    }

    /** The validated number in a setting: an integer, or decimal text such as `"19.99"`. */
    protected function getNumber(string $setting): int | string
    {
        $number = $this->getSettings()[$setting] ?? null;

        return (is_int($number) || (is_string($number) && is_numeric($number))) ? $number : throw new LogicException("The number operator needs a [{$setting}] setting.");
    }

    /** Formats a number in the request's locale, keeping every decimal place the rule holds. */
    protected function formatNumber(int | string $number): string
    {
        $places = is_string($number) && str_contains($number, '.') ? strlen(Str::afterLast($number, '.')) : 0;

        return Number::format((float) $number, maxPrecision: $places, locale: app()->getLocale()) ?: (string) $number;
    }

    /** The rule's aggregate of related records, such as `sum`. */
    protected function getAggregate(): ?string
    {
        $aggregate = $this->getSettings()['aggregate'] ?? null;

        return is_string($aggregate) && isset(self::AGGREGATES[$aggregate]) ? $aggregate : null;
    }

    protected function getNumberInput(string $name): TextInput
    {
        $input = TextInput::make($name)
            ->label(static fn (): string => Localization::get("filament-query-builder::query-builder.operators.number.form.{$name}.label"))
            ->required();

        return $this->getNumberConstraint()->isInteger() ? $input->integer() : $input->numeric();
    }

    /** @return list<Select> The aggregate choice, for rules on a path to several related records. */
    protected function getAggregateSchema(): array
    {
        if (! $this->getNumberConstraint()->canAggregate()) {
            return [];
        }

        return [Select::make('aggregate')
            ->label(static fn (): string => Localization::get('filament-query-builder::query-builder.operators.number.form.aggregate.label'))
            ->options(static fn (): array => array_map(
                static fn (string $key): string => Localization::get("filament-query-builder::query-builder.operators.number.aggregates.{$key}.label"),
                self::AGGREGATES,
            ))];
    }

    protected function getNumberConstraint(): NumberConstraint
    {
        $constraint = $this->getConstraint();

        return $constraint instanceof NumberConstraint ? $constraint : throw new LogicException('A number operator needs a number constraint.');
    }
}

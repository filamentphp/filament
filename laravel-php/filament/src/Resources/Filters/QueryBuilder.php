<?php

namespace Filament\Resources\Filters;

use Closure;
use Filament\Localization;
use Filament\QueryBuilder\Constraints\BooleanConstraint;
use Filament\QueryBuilder\Constraints\Constraint;
use Filament\QueryBuilder\Constraints\DateConstraint;
use Filament\QueryBuilder\Constraints\NumberConstraint;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\QueryBuilder\Forms\Components\RuleBuilder;
use Filament\Resources\Attribute;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

class QueryBuilder extends QueryFilter
{
    /** @var array<string, Constraint> | null */
    protected ?array $constraints = null;

    /** @var array<string, array<string, true>> */
    protected array $groups = [];

    /** @var int | Closure(mixed ...): (int | null) | null */
    protected int | Closure | null $maxRules = null;

    /** @var int | Closure(mixed ...): (int | null) | null */
    protected int | Closure | null $maxNestingDepth = null;

    /** @var array<string, array<string, Operator>> */
    private array $operators = [];

    public function __clone(): void
    {
        if ($this->constraints !== null) {
            $this->constraints = array_map(static fn (Constraint $constraint): Constraint => clone $constraint, $this->constraints);
        }
    }

    public static function make(?string $name = null): static
    {
        return parent::make($name ?? static::getDefaultName())->label(static fn (): string => Localization::get('filament-query-builder::query-builder.label'));
    }

    public static function getDefaultName(): string
    {
        return 'queryBuilder';
    }

    /** @param array<Constraint | array<Constraint>> $constraints */
    public function constraints(array $constraints): static
    {
        $this->constraints ??= [];

        foreach ($constraints as $group => $items) {
            foreach (is_array($items) ? $items : [$items] as $constraint) {
                $name = $constraint->getName();
                $this->constraints[$name] = $constraint;

                foreach (array_keys($this->groups) as $key) {
                    unset($this->groups[$key][$name]);
                }

                if (is_string($group) && is_array($items)) {
                    $this->groups[$group][$name] = true;
                }
            }
        }

        return $this;
    }

    /** @return array<string, Constraint> */
    public function getConstraints(): array
    {
        return $this->constraints ?? [];
    }

    public function getConstraint(string $name): ?Constraint
    {
        return $this->getConstraints()[$name] ?? null;
    }

    /** @return array<Constraint | array<Constraint>> */
    public function getGroupedConstraints(): array
    {
        $constraints = $this->getConstraints();
        $groups = [];

        foreach ($this->groups as $group => $names) {
            foreach (array_keys($names) as $name) {
                if (isset($constraints[$name])) {
                    $groups[$group][] = $constraints[$name];
                    unset($constraints[$name]);
                }
            }
        }

        return [...array_values($constraints), ...$groups];
    }

    public function maxRules(int | Closure | null $count): static
    {
        $this->maxRules = $count;

        return $this;
    }

    public function getMaxRules(): int
    {
        return ($this->maxRules instanceof Closure ? $this->evaluate($this->maxRules, ['filter' => $this]) : $this->maxRules) ?? 50;
    }

    public function maxNestingDepth(int | Closure | null $depth): static
    {
        $this->maxNestingDepth = $depth;

        return $this;
    }

    public function getMaxNestingDepth(): int
    {
        return ($this->maxNestingDepth instanceof Closure ? $this->evaluate($this->maxNestingDepth, ['filter' => $this]) : $this->maxNestingDepth) ?? 5;
    }

    /**
     * @param  array<string, Attribute>  $attributes
     * @param  array<string, Closure(bool=, ?string=): Builder<Model>>  $related  The authorized subqueries of the related values and aggregates among `$attributes`.
     *
     * @internal
     */
    public function forAttributes(array $attributes, ?Model $model, array $related = []): ?static
    {
        $filter = clone $this;

        if ($filter->constraints === null && $model !== null) {
            // Related values and aggregates the table reads aren't attributes of the model.
            foreach ($attributes + array_fill_keys(array_keys($related), null) as $name => $attribute) {
                $case = $attribute?->getAttributeCase();
                $definition = $case?->getAttribute();

                if (isset($related[$name])) {
                    // A related value's type belongs to another model, but a count or other aggregate is always a number.
                    $operation = str_contains($name, '.') ? null : ($related[$name]()->getQuery()->aggregate['function'] ?? null);

                    if (in_array($operation, ['count', 'sum', 'avg', 'min', 'max'], true)) {
                        $constraint = $case === null ? NumberConstraint::make($name) : NumberConstraint::fromAttribute($case);
                        $filter->constraints([$constraint->integer($operation === 'count')]);
                    }

                    continue;
                }

                // Rules on the model's key aren't useful filters.
                if (($name === $model->getKeyName()) || $definition?->getOptions($model) !== null || $model->hasAnyGetMutator($name)) {
                    continue;
                }

                $cast = $model->getCasts()[$name] ?? null;
                $castType = is_string($cast) ? strtolower(explode(':', $cast, 2)[0]) : null;
                $type = $cast === null ? $definition?->getType($model) : $castType;
                $hasTime = in_array($castType, ['datetime', 'immutable_datetime'], true) || (($cast === null) && in_array($name, $model->getDates(), true));

                if (($cast === 'string') || ($cast === null && $type === 'string')) {
                    $constraint = $case === null ? TextConstraint::make($name) : TextConstraint::fromAttribute($case);
                    $filter->constraints([$constraint->nullable()]);
                } elseif ($hasTime || in_array($castType, ['date', 'immutable_date'], true)) {
                    $constraint = $case === null ? DateConstraint::make($name) : DateConstraint::fromAttribute($case);
                    $filter->constraints([$constraint->time($hasTime)->nullable()]);
                } elseif (in_array($castType, ['bool', 'boolean'], true) || ($cast === null && $definition?->getType($model) === 'bool')) {
                    $constraint = $case === null ? BooleanConstraint::make($name) : BooleanConstraint::fromAttribute($case);
                    $filter->constraints([$constraint->nullable()]);
                } elseif (in_array($type, ['int', 'integer', 'float', 'double', 'real', 'decimal'], true)) {
                    $constraint = $case === null ? NumberConstraint::make($name) : NumberConstraint::fromAttribute($case);
                    $filter->constraints([$constraint->integer(in_array($type, ['int', 'integer'], true))->nullable()]);
                }
            }
        }

        // Resolve each target once. A later callback must not change the column after authorization.
        $declared = $filter->getConstraints();
        $filter->constraints = [];
        $filter->operators = [];

        foreach ($declared as $name => $constraint) {
            $target = $constraint->getAttribute();

            // Only number constraints compare related values and aggregates, through their authorized subqueries.
            $isRelated = isset($related[$target]);

            if (! ($isRelated || isset($attributes[$target])) || ($isRelated ? ! $constraint instanceof NumberConstraint : str_contains($target, '.')) || str_contains($target, '->') || ! $constraint->canViewAttribute()) {
                continue;
            }

            $constraint->attribute($target);

            if ($constraint instanceof NumberConstraint) {
                $constraint->relatedQuery($related[$target] ?? null);
            }
            $operators = array_filter($constraint->getOperators(), static fn (Operator $operator): bool => (! $isRelated) || $operator->comparesRelated());

            if ($operators !== []) {
                $filter->constraints[$name] = $constraint;
                $filter->operators[$name] = $operators;
            }
        }

        if ($filter->constraints === []) {
            return null;
        }

        $filter->maxRules = $filter->getMaxRules();
        $filter->maxNestingDepth = $filter->getMaxNestingDepth();

        if ($filter->maxRules < 1 || $filter->maxNestingDepth < 1) {
            throw new LogicException('Query builder limits must be positive.');
        }

        return $filter;
    }

    /**
     * @return array<string, array<string, Operator>>
     *
     * @internal
     */
    public function getAvailableOperators(): array
    {
        return $this->operators;
    }

    public function getFormField(): RuleBuilder
    {
        return RuleBuilder::make($this->getName())->label($this->getLabel())->filter($this);
    }

    /** @return array<string, mixed> */
    public function resolveValue(mixed $value, mixed $wire = null): array
    {
        $remaining = $this->getMaxRules();

        return $this->validateGroup($value, 1, $remaining, '', $wire);
    }

    /** @return array<string, mixed> */
    private function validateGroup(mixed $group, int $depth, int &$remaining, string $path, mixed $wire): array
    {
        $wireRules = $wire instanceof stdClass ? ($wire->rules ?? null) : null;

        if ($depth > $this->getMaxNestingDepth() || ! is_array($group) || count($group) !== 2
            || ! in_array($group['boolean'] ?? null, ['and', 'or'], true)
            || ($wire !== null && ! is_array($wireRules))
            || ! is_array($group['rules'] ?? null) || ! array_is_list($group['rules'])
            || $group['rules'] === [] || count($group['rules']) > $remaining) {
            throw new InvalidSelection('filters.' . $this->name);
        }

        $rules = [];

        foreach ($group['rules'] as $index => $rule) {
            $prefix = "{$path}rules.{$index}.";
            $wireRule = is_array($wireRules) ? ($wireRules[$index] ?? null) : null;

            if (is_array($rule) && isset($rule['rules'])) {
                $rules[] = $this->validateGroup($rule, $depth + 1, $remaining, $prefix, $wireRule);

                continue;
            }

            if (--$remaining < 0 || ! is_array($rule) || ! is_string($rule['constraint'] ?? null) || ! is_string($rule['operator'] ?? null)
                || array_diff_key($rule, array_flip(['constraint', 'operator', 'settings']))) {
                throw new InvalidSelection('filters.' . $this->name);
            }

            $input = array_key_exists('settings', $rule) ? $rule['settings'] : [];

            if (! is_array($input) || ($wireRule instanceof stdClass && isset($wireRule->settings) && ! ($wireRule->settings instanceof stdClass))) {
                throw new InvalidSelection('filters.' . $this->name);
            }

            $settings = [];

            foreach ($input as $key => $value) {
                if (! is_string($key)) {
                    throw new InvalidSelection('filters.' . $this->name);
                }
                $settings[$key] = $value;
            }

            $operator = $this->operatorFor($rule['constraint'], $rule['operator']);

            try {
                $settings = $operator->validatedSettings($settings);
            } catch (InvalidSelection) {
                throw new InvalidSelection('filters.' . $this->name);
            } catch (ValidationException $exception) {
                $messages = [];

                foreach ($exception->errors() as $field => $errors) {
                    $messages["{$prefix}settings.{$field}"] = $errors;
                }

                throw ValidationException::withMessages($messages);
            }

            $rules[] = [
                'constraint' => $rule['constraint'],
                'attribute' => $operator->getConstraint()->getAttribute(),
                'operator' => $rule['operator'],
                ...$settings === [] ? [] : ['settings' => $settings],
            ];
        }

        return ['boolean' => $group['boolean'], 'rules' => $rules];
    }

    private function operatorFor(string $constraint, string $name): Operator
    {
        $inverse = str_ends_with($name, '.inverse');
        $operator = $this->operators[$constraint][$inverse ? substr($name, 0, -8) : $name] ?? throw new InvalidSelection('filters.' . $this->name);

        return clone $operator;
    }

    /**
     * @param  array<array-key, mixed>  $group
     * @return iterable<int, Operator | array<array-key, mixed>>
     */
    private function rules(array $group): iterable
    {
        /** @var list<array{constraint:string, operator:string, settings?:array<array-key, mixed>} | array{rules:list<mixed>}> $rules */
        $rules = $group['rules'];

        foreach ($rules as $index => $rule) {
            if (isset($rule['rules'])) {
                yield $index => $rule;

                continue;
            }

            $operator = $this->operatorFor($rule['constraint'], $rule['operator']);
            $inverse = str_ends_with($rule['operator'], '.inverse');
            $settings = $rule['settings'] ?? [];
            $constraint = (clone $operator->getConstraint())->settings($settings)->inverse($inverse);

            yield $index => $operator->constraint($constraint)->settings($settings)->inverse($inverse);
        }
    }

    /**
     * Adds each operator's description to a validated rule tree for data sources other than models.
     *
     * @param  array<array-key, mixed>  $group
     * @return array<array-key, mixed>
     *
     * @internal
     */
    public function describe(array $group): array
    {
        /** @var list<array<array-key, mixed>> $originals */
        $originals = $group['rules'];
        $rules = [];

        foreach ($this->rules($group) as $index => $rule) {
            $rules[] = $rule instanceof Operator ? [...$originals[$index], ...$rule->describe()] : $this->describe($rule);
        }

        return ['boolean' => $group['boolean'], 'rules' => $rules];
    }

    public function apply(Builder $query, array $data = [], PaginationMode $mode = PaginationMode::Default): Builder
    {
        if ($this->modifyQueryUsing !== null) {
            $key = $query->getModel()->getQualifiedKeyName();
            ListSelection::restrictToKeys($query, parent::apply(clone $query, $data)->toBase()->reorder()->select($key), $mode);

            return $query;
        }

        $query->where(fn (Builder $group) => $this->applyGroup($group, $data, $query, $mode));

        return $query;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<array-key, mixed>  $data
     * @param  Builder<Model>  $source
     */
    private function applyGroup(Builder $query, array $data, Builder $source, PaginationMode $mode): void
    {
        foreach ($this->rules($data) as $rule) {
            $query->where(function (Builder $branch) use ($rule, $source, $mode): void {
                if (! ($rule instanceof Operator)) {
                    $this->applyGroup($branch, $rule, $source, $mode);

                    return;
                }

                // Eloquent discards joins on nested WHERE builders. Keep custom queries scoped
                // to the source and intersect their keys inside this branch only.
                if ($rule->requiresScopedQuery()) {
                    $key = $source->getModel()->getQualifiedKeyName();
                    ListSelection::restrictToKeys($branch, $rule->applyToBaseQuery(clone $source)->toBase()->reorder()->select($key), $mode);

                    return;
                }

                $rule->applyToBaseQuery($branch);
            }, boolean: $data['boolean'] === 'or' ? 'or' : 'and');
        }
    }

    public function getIndicators(array $data): array
    {
        if ($this->indicator !== null || $this->indicateUsing !== null) {
            return parent::getIndicators($data);
        }

        return [Indicator::make($this->summary($data))];
    }

    /** @param array<array-key, mixed> $group */
    private function summary(array $group): string
    {
        $parts = [];

        foreach ($this->rules($group) as $rule) {
            $parts[] = $rule instanceof Operator ? $rule->getSummary() : '(' . $this->summary($rule) . ')';
        }

        $separator = $group['boolean'] === 'and' ? Localization::get('filament-query-builder::query-builder.form.rules.item.and') : Localization::get('filament-query-builder::query-builder.form.or_groups.block.or');

        return implode(' ' . $separator . ' ', $parts);
    }
}

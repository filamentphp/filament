<?php

namespace Filament\Forms\Concerns;

use BackedEnum;
use Brick\Math\BigDecimal;
use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Forms\FormState;
use Filament\Localization;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Translation\PotentiallyTranslatedString;
use Illuminate\Validation\Rule;

/**
 * Shortcuts that add Laravel validation rules to a field. A path to another field resolves as `$get()` does:
 * relative to the field's container, with `../` going up a level and a leading `/` starting from the form.
 */
trait CanBeValidated
{
    protected string | Closure | null $regexPattern = null;

    /** @var array<scalar | BackedEnum> | Arrayable<array-key, scalar | BackedEnum> | string | Closure | null */
    protected array | Arrayable | string | Closure | null $inValidationRuleValues = null;

    protected bool | Closure $shouldUniqueValidationIgnoreRecordByDefault = true;

    /** @param bool | Expression<bool> | Closure $condition */
    public function activeUrl(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('active_url', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function alpha(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('alpha', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function alphaDash(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('alpha_dash', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function alphaNum(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('alpha_num', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function ascii(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('ascii', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function confirmed(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('confirmed', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function filled(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('filled', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function hexColor(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('hex_color', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function ip(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('ip', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function ipv4(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('ipv4', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function ipv6(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('ipv6', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function json(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('json', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function macAddress(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('mac_address', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function prohibited(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('prohibited', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function string(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('string', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function ulid(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('ulid', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function uuid(bool | Expression | Closure $condition = true): static
    {
        return $this->rule('uuid', $condition);
    }

    public function nullable(bool | Closure $condition = true): static
    {
        if (is_bool($condition)) {
            return $this->required(! $condition);
        }

        return $this->required(static fn (Field $component, Context $context): bool => ! $component->evaluateBoolean($condition, $context));
    }

    /**
     * @param  array<scalar | BackedEnum> | Arrayable<array-key, scalar | BackedEnum> | string | Closure  $values
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function doesntStartWith(array | Arrayable | string | Closure $values, bool | Expression | Closure $condition = true): static
    {
        return $this->valuesRule('doesnt_start_with', $values, $condition);
    }

    /**
     * @param  array<scalar | BackedEnum> | Arrayable<array-key, scalar | BackedEnum> | string | Closure  $values
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function doesntEndWith(array | Arrayable | string | Closure $values, bool | Expression | Closure $condition = true): static
    {
        return $this->valuesRule('doesnt_end_with', $values, $condition);
    }

    /**
     * @param  array<scalar | BackedEnum> | Arrayable<array-key, scalar | BackedEnum> | string | Closure  $values
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function endsWith(array | Arrayable | string | Closure $values, bool | Expression | Closure $condition = true): static
    {
        return $this->valuesRule('ends_with', $values, $condition);
    }

    /**
     * @param  array<scalar | BackedEnum> | Arrayable<array-key, scalar | BackedEnum> | string | Closure  $values
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function startsWith(array | Arrayable | string | Closure $values, bool | Expression | Closure $condition = true): static
    {
        return $this->valuesRule('starts_with', $values, $condition);
    }

    /**
     * @param  array<scalar | BackedEnum> | Arrayable<array-key, scalar | BackedEnum> | string | Closure | null  $values
     */
    public function in(array | Arrayable | string | Closure | null $values, bool | Closure $condition = true): static
    {
        if (! $condition) {
            $values = null;
        } elseif ($condition instanceof Closure) {
            $values = static fn (Field $component, Context $context): mixed => $component->evaluateBoolean($condition, $context) ? $component->evaluate($values, $context) : null;
        }

        $this->inValidationRuleValues = $values;

        return $this;
    }

    /**
     * @param  array<scalar | BackedEnum> | Arrayable<array-key, scalar | BackedEnum> | string | Closure  $values
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function notIn(array | Arrayable | string | Closure $values, bool | Expression | Closure $condition = true): static
    {
        return $this->rule(static fn (Field $component, Context $context): array => [Rule::notIn(static::toRuleValues($component->evaluate($values, $context)))], $condition);
    }

    public function multipleOf(int | float | Closure $value): static
    {
        return $this->rule(static function (Field $component, Context $context) use ($value): array {
            $value = static::toRuleString($component->evaluate($value, $context));

            return $value !== null ? ["multiple_of:{$value}"] : [];
        });
    }

    public function regex(string | Closure | null $pattern): static
    {
        $this->regexPattern = $pattern;

        return $this;
    }

    public function getRegexPattern(Context $context): ?string
    {
        return static::toRuleString($this->evaluate($this->regexPattern, $context));
    }

    public function notRegex(string | Closure | null $pattern): static
    {
        return $this->rule(static function (Field $component, Context $context) use ($pattern): array {
            $pattern = static::toRuleString($component->evaluate($pattern, $context));

            return $pattern !== null ? ["not_regex:{$pattern}"] : [];
        });
    }

    public function after(string | Closure $date, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldComparisonRule('after', $date, $isStatePathAbsolute);
    }

    public function afterOrEqual(string | Closure $date, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldComparisonRule('after_or_equal', $date, $isStatePathAbsolute);
    }

    public function before(string | Closure $date, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldComparisonRule('before', $date, $isStatePathAbsolute);
    }

    public function beforeOrEqual(string | Closure $date, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldComparisonRule('before_or_equal', $date, $isStatePathAbsolute);
    }

    public function different(string | Closure $statePath, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldComparisonRule('different', $statePath, $isStatePathAbsolute);
    }

    public function gt(string | Closure $statePath, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldComparisonRule('gt', $statePath, $isStatePathAbsolute);
    }

    public function gte(string | Closure $statePath, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldComparisonRule('gte', $statePath, $isStatePathAbsolute);
    }

    public function lt(string | Closure $statePath, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldComparisonRule('lt', $statePath, $isStatePathAbsolute);
    }

    public function lte(string | Closure $statePath, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldComparisonRule('lte', $statePath, $isStatePathAbsolute);
    }

    public function same(string | Closure $statePath, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldComparisonRule('same', $statePath, $isStatePathAbsolute);
    }

    public function requiredIfAccepted(string | Closure $statePath, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldComparisonRule('required_if_accepted', $statePath, $isStatePathAbsolute);
    }

    public function requiredIfDeclined(string | Closure $statePath, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldComparisonRule('required_if_declined', $statePath, $isStatePathAbsolute);
    }

    public function requiredIf(string | Closure $statePath, mixed $stateValues, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldValueComparisonRule('required_if', $statePath, $stateValues, $isStatePathAbsolute);
    }

    public function requiredUnless(string | Closure $statePath, mixed $stateValues, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldValueComparisonRule('required_unless', $statePath, $stateValues, $isStatePathAbsolute);
    }

    public function prohibitedIf(string | Closure $statePath, mixed $stateValues, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldValueComparisonRule('prohibited_if', $statePath, $stateValues, $isStatePathAbsolute);
    }

    public function prohibitedUnless(string | Closure $statePath, mixed $stateValues, bool $isStatePathAbsolute = false): static
    {
        return $this->fieldValueComparisonRule('prohibited_unless', $statePath, $stateValues, $isStatePathAbsolute);
    }

    /** @param string | array<string> | Closure $statePaths */
    public function requiredWith(string | array | Closure $statePaths, bool $isStatePathAbsolute = false): static
    {
        return $this->multiFieldComparisonRule('required_with', $statePaths, $isStatePathAbsolute);
    }

    /** @param string | array<string> | Closure $statePaths */
    public function requiredWithAll(string | array | Closure $statePaths, bool $isStatePathAbsolute = false): static
    {
        return $this->multiFieldComparisonRule('required_with_all', $statePaths, $isStatePathAbsolute);
    }

    /** @param string | array<string> | Closure $statePaths */
    public function requiredWithout(string | array | Closure $statePaths, bool $isStatePathAbsolute = false): static
    {
        return $this->multiFieldComparisonRule('required_without', $statePaths, $isStatePathAbsolute);
    }

    /** @param string | array<string> | Closure $statePaths */
    public function requiredWithoutAll(string | array | Closure $statePaths, bool $isStatePathAbsolute = false): static
    {
        return $this->multiFieldComparisonRule('required_without_all', $statePaths, $isStatePathAbsolute);
    }

    /** @param string | array<string> | Closure $statePaths */
    public function prohibits(string | array | Closure $statePaths, bool $isStatePathAbsolute = false): static
    {
        return $this->multiFieldComparisonRule('prohibits', $statePaths, $isStatePathAbsolute);
    }

    /** Without a table, the rule searches the table of the form's Eloquent subject type. */
    public function exists(string | Closure | null $table = null, string | Closure | null $column = null, ?Closure $modifyRuleUsing = null): static
    {
        return $this->rule(static function (Field $component, Context $context) use ($column, $modifyRuleUsing, $table): array {
            $table = static::toRuleString($component->evaluate($table, $context)) ?? static::getSubjectModel($context);

            if ($table === null) {
                return [];
            }

            // @phpstan-ignore filament.directQuery (`exists()` checks the Laravel table directly. Use `scopedExists()` for model scopes.)
            $rule = Rule::exists(static::toRuleTable($table), static::toRuleString($component->evaluate($column, $context)) ?? $component->getAttribute());

            if ($modifyRuleUsing !== null) {
                $rule = $component->evaluate($modifyRuleUsing, $context, ['rule' => $rule]) ?? $rule;
            }

            return [$rule];
        });
    }

    /** Without a table, the rule searches the table of the form's Eloquent subject type, ignoring the subject's record. */
    public function unique(string | Closure | null $table = null, string | Closure | null $column = null, Model | Closure | null $ignorable = null, ?bool $ignoreRecord = null, ?Closure $modifyRuleUsing = null): static
    {
        return $this->rule(static function (Field $component, Context $context) use ($column, $ignorable, $ignoreRecord, $modifyRuleUsing, $table): array {
            $table = static::toRuleString($component->evaluate($table, $context)) ?? static::getSubjectModel($context);

            if ($table === null) {
                return [];
            }

            $table = static::toRuleTable($table);
            // @phpstan-ignore filament.directQuery (`unique()` enforces table-wide uniqueness. Use `scopedUnique()` for model scopes.)
            $rule = Rule::unique($table, static::toRuleString($component->evaluate($column, $context)) ?? $component->getAttribute());
            $ignorable = $component->getUniqueValidationIgnorable($context, $ignorable, $ignoreRecord, $table);

            if ($ignorable !== null) {
                $rule->ignore($ignorable->getOriginal($ignorable->getKeyName()), $ignorable->getQualifiedKeyName());
            }

            if ($modifyRuleUsing !== null) {
                $rule = $component->evaluate($modifyRuleUsing, $context, ['rule' => $rule]) ?? $rule;
            }

            return [$rule];
        });
    }

    /**
     * Like `exists()`, but queries the model, so its global scopes apply.
     *
     * @param  class-string<Model> | Closure | null  $model
     */
    public function scopedExists(string | Closure | null $model = null, string | Closure | null $column = null, ?Closure $modifyQueryUsing = null): static
    {
        return $this->rule(static function (Field $component, Context $context) use ($column, $model, $modifyQueryUsing): array {
            $model = static::toRuleModel($component->evaluate($model, $context)) ?? static::getSubjectModel($context);

            if ($model === null) {
                return [];
            }

            $column = static::toRuleString($component->evaluate($column, $context)) ?? $component->getAttribute();

            return [static function (string $attribute, mixed $value, Closure $fail) use ($column, $component, $context, $model, $modifyQueryUsing): void {
                $query = $component->modifyRuleQuery($context->newQuery($model)->where($column, $value), $modifyQueryUsing, $context);

                if (! $query->useWritePdo()->exists()) {
                    $component->failRule($fail, 'exists', $context);
                }
            }];
        });
    }

    /**
     * Like `unique()`, but queries the model, so its global scopes apply.
     *
     * @param  class-string<Model> | Closure | null  $model
     */
    public function scopedUnique(string | Closure | null $model = null, string | Closure | null $column = null, Model | Closure | null $ignorable = null, ?bool $ignoreRecord = null, ?Closure $modifyQueryUsing = null): static
    {
        return $this->rule(static function (Field $component, Context $context) use ($column, $ignorable, $ignoreRecord, $model, $modifyQueryUsing): array {
            $model = static::toRuleModel($component->evaluate($model, $context)) ?? static::getSubjectModel($context);

            if ($model === null) {
                return [];
            }

            $column = static::toRuleString($component->evaluate($column, $context)) ?? $component->getAttribute();
            $ignorable = $component->getUniqueValidationIgnorable($context, $ignorable, $ignoreRecord, static::toRuleTable($model));

            return [static function (string $attribute, mixed $value, Closure $fail) use ($column, $component, $context, $ignorable, $model, $modifyQueryUsing): void {
                $query = $context->newQuery($model)->where($column, $value);

                if ($ignorable !== null) {
                    $query->whereKeyNot($ignorable->getKey());
                }

                $query = $component->modifyRuleQuery($query, $modifyQueryUsing, $context);

                if ($query->useWritePdo()->exists()) {
                    $component->failRule($fail, 'unique', $context);
                }
            }];
        });
    }

    /**
     * Inside a repeater item, the value must differ from the same field's value in the repeater's other items.
     * A boolean allows one selected item, and when the field is required, needs one.
     *
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function distinct(bool | Expression | Closure $condition = true): static
    {
        return $this->rule(static fn (Field $component, Context $context): array => [
            static function (string $attribute, mixed $value, Closure $fail) use ($component, $context): void {
                $component->validateDistinct($context, $value, $fail);
            },
        ], $condition);
    }

    /**
     * @internal
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validateDistinct(Context $context, mixed $value, Closure $fail): void
    {
        if (blank($value) || $context->getParentRepeaterItemKey() === null) {
            return;
        }

        $siblings = $this->getSiblingRepeaterItemStates($context);

        if ($context->resolveDistinctSibling !== null) {
            foreach ($siblings as $path => $sibling) {
                $siblings[$path] = ($context->resolveDistinctSibling)($path, $sibling);
            }
        }

        $normalize = static fn (mixed $value): mixed => $value instanceof BackedEnum ? $value->value : $value;

        if (is_bool($value)) {
            $isSiblingSelected = in_array(true, $siblings, strict: true);

            if ($value && $isSiblingSelected) {
                $this->failRule($fail, 'distinct.only_one_must_be_selected', $context, Localization::get('filament-forms::validation.distinct.only_one_must_be_selected'));
            } elseif ((! $value) && (! $isSiblingSelected) && $siblings !== [] && $this->isRequired($context)) {
                $this->failRule($fail, 'distinct.must_be_selected', $context, Localization::get('filament-forms::validation.distinct.must_be_selected'));
            }

            return;
        }

        if (is_array($value)) {
            $value = static::toRuleValues($value);
            $isDuplicate = array_any($siblings, static fn (mixed $sibling): bool => is_array($sibling) && array_intersect(static::toRuleValues($sibling), $value) !== []);
        } else {
            $isDuplicate = array_any($siblings, static fn (mixed $sibling): bool => static::isLooselyEqual($normalize($value), $normalize($sibling)));
        }

        if ($isDuplicate) {
            $this->failRule($fail, 'distinct', $context);
        }
    }

    /**
     * @internal
     *
     * The field's state in each other item of its parent repeater, keyed by the absolute state path of the field in that item.
     *
     * @return array<string, mixed>
     */
    public function getSiblingRepeaterItemStates(Context $context): array
    {
        $repeaterPath = $context->getParentRepeaterStatePath();
        $itemKey = $context->getParentRepeaterItemKey();

        if ($repeaterPath === null || $itemKey === null) {
            return [];
        }

        $path = Str::after(FormState::relative($context->getContainer(), $this->getName()), "{$repeaterPath}.{$itemKey}.");
        $items = $context->getRaw("/{$repeaterPath}");
        $states = [];

        foreach (is_array($items) ? Arr::except($items, [$itemKey]) : [] as $key => $item) {
            $states["{$repeaterPath}.{$key}.{$path}"] = data_get($item, $path);
        }

        return $states;
    }

    public function uniqueValidationIgnoresRecordByDefault(bool | Closure $condition = true): static
    {
        $this->shouldUniqueValidationIgnoreRecordByDefault = $condition;

        return $this;
    }

    public function shouldUniqueValidationIgnoreRecordByDefault(Context $context): bool
    {
        return $this->evaluateBoolean($this->shouldUniqueValidationIgnoreRecordByDefault, $context);
    }

    /** @return list<mixed> */
    protected function getShortcutRules(Context $context): array
    {
        $rules = [];

        if (filled($values = $this->evaluate($this->inValidationRuleValues, $context))) {
            $rule = Rule::in(static::toRuleValues($values));
            $rules = is_array($context->get($this->getName())) ? ['array', $rule] : [$rule];
        }

        if (filled($pattern = $this->getRegexPattern($context))) {
            $rules[] = "regex:{$pattern}";
        }

        return $rules;
    }

    /** @internal */
    /** The subject's record is only ignored when it belongs to `$table`. */
    public function getUniqueValidationIgnorable(Context $context, Model | Closure | null $ignorable, ?bool $ignoreRecord, string $table): ?Model
    {
        $ignorable = $this->evaluate($ignorable, $context);
        $ignorable = $ignorable instanceof Model ? $ignorable : null;

        if ($ignorable !== null || ! ($ignoreRecord ?? $this->shouldUniqueValidationIgnoreRecordByDefault($context))) {
            return $ignorable;
        }

        $subject = $context->getSubject();

        if (! ($subject instanceof Model && $subject->exists)) {
            return null;
        }

        return in_array($table, [$subject->getTable(), static::toRuleTable($subject::class)], strict: true) ? $subject : null;
    }

    /** Uses a model's connection and table, as Laravel does for namespaced model classes. */
    protected static function toRuleTable(string $table): string
    {
        if (! is_subclass_of($table, Model::class)) {
            return $table;
        }

        $model = app($table);

        return filled($connection = $model->getConnectionName()) ? "{$connection}.{$model->getTable()}" : $model->getTable();
    }

    /** @return class-string<Model> | null */
    protected static function getSubjectModel(Context $context): ?string
    {
        $type = $context->getSubjectType();

        return ($type !== null && is_subclass_of($type, Model::class)) ? $type : null;
    }

    /**
     * @param  array<scalar | BackedEnum> | Arrayable<array-key, scalar | BackedEnum> | string | Closure  $values
     * @param  bool | Expression<bool> | Closure  $condition
     */
    protected function valuesRule(string $rule, array | Arrayable | string | Closure $values, bool | Expression | Closure $condition): static
    {
        return $this->rule(static fn (Field $component, Context $context): array => [$rule . ':' . implode(',', static::toRuleValues($component->evaluate($values, $context)))], $condition);
    }

    protected function fieldComparisonRule(string $rule, string | Closure $statePath, bool $isStatePathAbsolute): static
    {
        return $this->rule(static function (Field $component, Context $context) use ($isStatePathAbsolute, $rule, $statePath): array {
            $statePath = static::toRuleString($component->evaluate($statePath, $context));

            return $statePath !== null ? ["{$rule}:" . static::toRuleStatePath($statePath, $isStatePathAbsolute)] : [];
        });
    }

    protected function fieldValueComparisonRule(string $rule, string | Closure $statePath, mixed $stateValues, bool $isStatePathAbsolute): static
    {
        return $this->rule(static function (Field $component, Context $context) use ($isStatePathAbsolute, $rule, $statePath, $stateValues): array {
            $statePath = static::toRuleString($component->evaluate($statePath, $context));

            if ($statePath === null) {
                return [];
            }

            $stateValues = $component->evaluate($stateValues, $context);
            $stateValues = array_map(
                static fn (mixed $value): string => is_bool($value) ? ($value ? 'true' : 'false') : (static::toRuleString($value) ?? ''),
                is_array($stateValues) ? $stateValues : [$stateValues],
            );

            return ["{$rule}:" . implode(',', [static::toRuleStatePath($statePath, $isStatePathAbsolute), ...$stateValues])];
        });
    }

    /** @param string | array<string> | Closure $statePaths */
    protected function multiFieldComparisonRule(string $rule, string | array | Closure $statePaths, bool $isStatePathAbsolute): static
    {
        return $this->rule(static function (Field $component, Context $context) use ($isStatePathAbsolute, $rule, $statePaths): array {
            $statePaths = array_filter(static::toRuleValues($component->evaluate($statePaths, $context)), static fn (string $statePath): bool => $statePath !== '');

            if ($statePaths === []) {
                return [];
            }

            return ["{$rule}:" . implode(',', array_map(static fn (string $statePath): string => static::toRuleStatePath($statePath, $isStatePathAbsolute), $statePaths))];
        });
    }

    protected static function toRuleStatePath(string $statePath, bool $isStatePathAbsolute): string
    {
        return ($isStatePathAbsolute && ! str_starts_with($statePath, '/')) ? "/{$statePath}" : $statePath;
    }

    /** @return list<string> */
    protected static function toRuleValues(mixed $values): array
    {
        $values = $values instanceof Arrayable ? $values->toArray() : $values;
        $values = is_string($values) ? explode(',', $values) : (is_array($values) ? $values : []);

        return array_values(array_map(static fn (mixed $value): string => static::toRuleString(is_string($value) ? trim($value) : $value) ?? '', $values));
    }

    protected static function toRuleString(mixed $value): ?string
    {
        $value = $value instanceof BackedEnum ? $value->value : $value;

        return (is_scalar($value) && ! is_bool($value) && $value !== '') ? (string) $value : null;
    }

    /** @return class-string<Model> | null */
    protected static function toRuleModel(mixed $model): ?string
    {
        return (is_string($model) && is_subclass_of($model, Model::class)) ? $model : null;
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected function modifyRuleQuery(Builder $query, ?Closure $modifyQueryUsing, Context $context): Builder
    {
        $modified = $modifyQueryUsing === null ? null : $this->evaluate($modifyQueryUsing, $context, ['query' => $query]);

        return $modified instanceof Builder ? $modified : $query;
    }

    /**
     * Fails a closure rule with the field's message for `$rule`, or Laravel's translated one.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    protected function failRule(Closure $fail, string $rule, Context $context, ?string $default = null): void
    {
        $message = $this->getValidationMessages($context)[$rule] ?? $default;

        $message === null ? $fail("validation.{$rule}")->translate() : $fail($message);
    }

    /** Whether `distinct()` treats two values as the same: equal as text, or as numbers when both are numeric. A blank value matches nothing. */
    protected static function isLooselyEqual(mixed $value, mixed $other): bool
    {
        if (blank($value) || blank($other) || is_array($value) || is_array($other)) {
            return false;
        }

        if (is_numeric($value) && is_numeric($other)) {
            $left = is_float($value) ? TextInput::formatNumber($value) : trim((string) $value);
            $right = is_float($other) ? TextInput::formatNumber($other) : trim((string) $other);

            if (strpbrk($left . $right, 'eE') === false) {
                return BigDecimal::of($left)->isEqualTo($right);
            }

            return (float) $value === (float) $other;
        }

        return static::toRuleString($value) === static::toRuleString($other);
    }
}

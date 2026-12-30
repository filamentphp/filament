<?php

namespace Filament\Forms\Components\Concerns;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Contracts\HasDescription;
use Filament\EnumPresentation;
use Filament\Expression;
use Filament\Forms\SelectOption;
use Filament\Html;
use Filament\Localization;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;
use UnitEnum;

/** @phpstan-import-type SelectOptionData from SelectOption */
trait HasOptions
{
    /** @var array<array-key, mixed> | class-string<UnitEnum> | Expression<mixed> | Closure | null */
    protected array | string | Expression | Closure | null $options = null;

    /** @var class-string<UnitEnum> | Closure | null */
    protected string | Closure | null $enum = null;

    /** @var list<bool | Closure> */
    protected array $isOptionDisabled = [];

    protected bool $shouldDisableOptionsWhenSelectedInSiblingRepeaterItems = false;

    /** @var bool | Closure(mixed ...): bool | null */
    private bool | Closure | null $shouldFixIndistinctState = null;

    protected function hasFixedOptions(): bool
    {
        return $this->options instanceof Expression || is_string($this->options) || $this->options === null
            || (is_array($this->options) && array_all($this->options, static fn (mixed $option): bool => ! $option instanceof SelectOption || $option::class === SelectOption::class));
    }

    public function dependsOnSiblingItems(): bool
    {
        return $this->shouldDisableOptionsWhenSelectedInSiblingRepeaterItems;
    }

    /** @param array<array-key, mixed> | Arrayable<*, *> | class-string<UnitEnum> | Expression<mixed> | Closure | null $options */
    protected function setOptions(array | Arrayable | string | Expression | Closure | null $options): static
    {
        if ($options instanceof Expression) {
            $options->checkUntypedResultItems(SelectOption::class, function (array | stdClass $option): void {
                $items = match (true) {
                    is_array($option) => $option,
                    is_array($option->options ?? null) => $option->options,
                    default => [$option],
                };

                foreach ($items as $item) {
                    if ($item instanceof stdClass && ($item->label ?? null) instanceof stdClass) {
                        throw $this->invalidOptionException();
                    }
                }
            });
        }

        $this->options = $options instanceof Arrayable ? $options->toArray() : $options;

        return $this;
    }

    /** @param class-string<UnitEnum> | Closure | null $enum */
    public function enum(string | Closure | null $enum): static
    {
        $this->enum = $enum;

        return $this;
    }

    /** @return class-string<UnitEnum> | null */
    public function getEnum(Context $context): ?string
    {
        $enum = $this->enum ?? (is_string($this->options) ? $this->options : null);
        $enum = $enum instanceof Closure ? $this->evaluate($enum, $context->inside('')) : $enum;

        if ($enum !== null && ! (is_string($enum) && enum_exists($enum))) {
            throw new LogicException('enum() must be an enum class name.');
        }

        return $enum;
    }

    /** @return list<string> | null */
    public function getEnumValues(Context $context): ?array
    {
        $enum = $this->getEnum($context);

        return $enum === null ? null : array_map(static::getEnumCaseValue(...), $enum::cases());
    }

    /**
     * The values of fixed options that aren't disabled, within a fixed enum, or `null` when a callback or expression supplies them.
     * Ignores `disableOptionWhen()` conditions, which may depend on the form.
     *
     * @return list<string> | null
     */
    protected function getFixedOptionValues(): ?array
    {
        $enum = $this->enum ?? (is_string($this->options) ? $this->options : null);

        if ((! is_string($enum) && $enum !== null) || $this->options instanceof Closure || $this->options instanceof Expression) {
            return null;
        }

        $cases = $enum === null ? null : array_map(static::getEnumCaseValue(...), $enum::cases());

        if ($this->isBoolean) {
            return $cases === null ? ['1', '0'] : array_values(array_intersect(['1', '0'], $cases));
        }

        if (! is_array($this->options)) {
            return $cases;
        }

        $values = [];

        foreach ($this->normalizeOptions($this->options) as $option) {
            foreach (array_key_exists('options', $option) ? $option['options'] : [$option] as $item) {
                if (! ($item['disabled'] ?? false)) {
                    $values[] = $item['value'];
                }
            }
        }

        $values = array_values(array_unique($values));

        return $cases === null ? $values : array_values(array_intersect($values, $cases));
    }

    protected static function getEnumCaseValue(UnitEnum $case): string
    {
        return $case instanceof BackedEnum ? (string) $case->value : $case->name;
    }

    protected function validateOptions(): void
    {
        if ((is_string($this->enum) && ! enum_exists($this->enum)) || (is_string($this->options) && ! enum_exists($this->options))) {
            throw new LogicException('enum() must be an enum class name.');
        }

        if (is_array($this->options)) {
            $this->normalizeOptions($this->options);
        }
    }

    /** @param array<string, mixed> $parameters */
    protected function evaluateOptions(Context $context, array $parameters = []): mixed
    {
        if ($this->isBoolean && is_array($this->options)) {
            return [
                1 => $this->options[1] ?? Localization::get(self::BOOLEAN_LABELS . '.true'),
                0 => $this->options[0] ?? Localization::get(self::BOOLEAN_LABELS . '.false'),
            ];
        }

        $isolated = clone $context;
        $isolated->state = clone $context->state;

        return $this->evaluate($this->options, $isolated, $parameters) ?? $this->getEnum($context);
    }

    /**
     * @template TOption
     *
     * @param  Closure(int | string, mixed): TOption  $map
     * @return list<TOption>
     */
    protected function mapOptions(mixed $options, Closure $map): array
    {
        $result = [];

        foreach ($this->getOptionItems($options) as $value => $option) {
            $result[] = $map($value, $option);
        }

        return $result;
    }

    /**
     * Each option's own value keyed by the text the browser holds. Only `SelectOption` values and enum cases are typed; array keys stay text.
     *
     * @return array<string, mixed>
     */
    protected function getOptionValues(Context $context, mixed $options, bool $fromLabels = false): array
    {
        $values = [];
        $options = $this->mapOptions($options, function (int | string $key, mixed $option): array {
            $normalized = $this->normalizeOption($key, $option);

            return [$normalized, match (true) {
                $option instanceof SelectOption => $option->getValue(),
                $option instanceof UnitEnum => $option,
                default => $normalized['value'],
            }];
        });
        // Label callback results are disabled after filtering to the requested values, and conflicting duplicates are rejected there.
        $siblingValues = $fromLabels ? null : $this->getSiblingRepeaterItemValues($context);
        $disabledValues = [];

        foreach ($options as $option) {
            $items = array_key_exists('options', $option) ? $option['options'] : [$option];
            $normalizedItems = array_column($items, 0);

            foreach ($siblingValues === null ? $normalizedItems : $this->disableOptions($context, $normalizedItems, $siblingValues) as $index => $normalized) {
                if ($normalized['disabled'] ?? false) {
                    $disabledValues += [$normalized['value'] => $items[$index][1]];
                } elseif (! array_key_exists($normalized['value'], $values)) {
                    $values[$normalized['value']] = $items[$index][1];
                }
            }
        }

        // An enabled option wins a shared value, but a field submitted while disabled or hidden can hold a disabled option's value without validation.
        $values += $disabledValues;

        $enum = $this->getEnum($context);

        foreach ($enum === null ? [] : $enum::cases() as $case) {
            $text = static::getEnumCaseValue($case);

            if (array_key_exists($text, $values)) {
                $values[$text] = $case;
            }
        }

        return $values;
    }

    /** @return array<array-key, mixed> */
    protected function getOptionItems(mixed $options): array
    {
        if ($options === null) {
            return [];
        }

        if (is_string($options) && enum_exists($options)) {
            return $options::cases();
        }

        if ($options instanceof Arrayable) {
            $options = $options->toArray();
        }

        if (! is_array($options)) {
            throw new LogicException('Options must be a value-to-label array, a list of SelectOption instances or an enum class. Expressions must return a list of options.');
        }

        return $options;
    }

    /** @return SelectOptionData */
    protected function normalizeOption(int | string $value, mixed $option): array
    {
        $case = $option instanceof SelectOption ? $option->getValue() : $option;

        if ($option instanceof SelectOption) {
            $option = $option->jsonSerialize();
            $label = $option['label'];
        } elseif ($option instanceof stdClass) {
            $option = (array) $option;
        } elseif (is_string($option) || $option instanceof Htmlable) {
            $option = ['value' => (string) $value, 'label' => $option];
        } elseif ($option instanceof UnitEnum) {
            $option = [
                'value' => static::getEnumCaseValue($option),
                'label' => EnumPresentation::label($option),
            ];
        }

        if (is_array($option) && array_key_exists('options', $option)) {
            throw new LogicException('Groups cannot contain groups, and radio options cannot be grouped.');
        }

        if (! is_array($option) || ! is_string($option['value'] ?? null) || (isset($option['disabled']) && ! is_bool($option['disabled']))) {
            throw new LogicException('Each option must have a string value and an optional boolean disabled flag.');
        }

        $label ??= $this->normalizeOptionText($option['label'] ?? null, fromExpression: $this->options instanceof Expression);
        $description = $case instanceof HasDescription ? $case->getDescription() : null;

        return [
            'value' => $option['value'],
            'label' => $label,
            ...(filled($description) ? ['description' => $this->normalizeOptionText($description)] : []),
            ...(($option['disabled'] ?? false) ? ['disabled' => true] : []),
        ];
    }

    /** @return string | array{html: string, plain: string} */
    protected function normalizeOptionText(mixed $text, bool $fromExpression = false): string | array
    {
        if (is_string($text) || $text instanceof Htmlable) {
            return Html::content($text);
        }

        // Expression items were checked against their PHP types before accepting their serialized labels.
        if ($fromExpression && $text instanceof stdClass && is_string($text->html ?? null) && is_string($text->plain ?? null)) {
            return Html::content(new HtmlString($text->html));
        }

        if (is_array($text) || $text instanceof stdClass) {
            throw $this->invalidOptionException();
        }

        throw new LogicException('Option labels and descriptions must be text or HTML.');
    }

    private function invalidOptionException(): ValidationException
    {
        return ValidationException::withMessages([$this->getName() => Localization::get('filament-forms::validation.select.invalid_option')]);
    }

    public function hasDisabledOptions(): bool
    {
        return $this->isOptionDisabled !== [] || $this->dependsOnSiblingItems();
    }

    protected function isOptionDisabledByCondition(string $value, string $label, Context $context): bool
    {
        foreach ($this->isOptionDisabled as $condition) {
            $isolated = clone $context;
            $isolated->state = clone $context->state;

            if ($this->evaluate($condition, $isolated, ['value' => $value, 'label' => $label])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<SelectOptionData>  $options
     * @param  list<string>  $siblingValues
     * @return list<SelectOptionData>
     */
    protected function disableOptions(Context $context, array $options, array $siblingValues): array
    {
        if ($this->isOptionDisabled === [] && $siblingValues === []) {
            return $options;
        }

        foreach ($options as &$option) {
            if ($option['disabled'] ?? false) {
                continue;
            }

            $label = $option['label'];

            if (in_array($option['value'], $siblingValues, strict: true) || $this->isOptionDisabledByCondition($option['value'], is_string($label) ? $label : $label['plain'], $context)) {
                $option['disabled'] = true;
            }
        }

        return $options;
    }

    /**
     * @param  list<SelectOptionData>  $options
     * @return array<array-key, string | array{html: string, plain: string}>
     */
    public function getEnabledLabels(array $options): array
    {
        $labels = [];

        foreach ($options as $option) {
            if (! ($option['disabled'] ?? false)) {
                $labels[$option['value']] ??= $option['label'];
            }
        }

        return $labels;
    }

    public function fixIndistinctState(bool | Closure $condition = true): static
    {
        $shouldFix = static function (self $component, Context $context): bool {
            $isolated = clone $context;
            $isolated->state = clone $context->state;

            return $component->evaluateBoolean($component->shouldFixIndistinctState ?? false, $isolated);
        };

        if ($this->shouldFixIndistinctState === null) {
            $this->distinct($shouldFix);
            $this->afterStateUpdated(static function (self $component, Context $context, mixed $state) use ($shouldFix): void {
                $values = static::toRuleValues(is_array($state) ? $state : [$state]);
                $values = array_filter($values, static fn (string $value): bool => $value !== '');

                if ($values === [] || ! $shouldFix($component, $context)) {
                    return;
                }

                foreach ($component->getSiblingRepeaterItemStates($context) as $path => $siblingState) {
                    if (isset($context->laterUpdates[$path])) {
                        continue;
                    }

                    if (is_array($siblingState)) {
                        $remaining = array_values(array_filter($siblingState, static fn (mixed $siblingValue): bool => ! in_array(static::toRuleString($siblingValue), $values, strict: true)));

                        if (count($remaining) !== count($siblingState)) {
                            $context->set("/{$path}", $remaining);
                        }
                    } elseif (in_array(static::toRuleString($siblingState), $values, strict: true)) {
                        $context->set("/{$path}", null);
                    }
                }
            });
        }

        $this->shouldFixIndistinctState = $condition;

        return $this->live($condition instanceof Closure ? $shouldFix : $condition);
    }

    public function disableOptionsWhenSelectedInSiblingRepeaterItems(): static
    {
        $this->distinct();
        $this->live();
        $this->shouldDisableOptionsWhenSelectedInSiblingRepeaterItems = true;

        return $this;
    }

    /** @return list<string> */
    protected function getSiblingRepeaterItemValues(Context $context): array
    {
        if (! $this->shouldDisableOptionsWhenSelectedInSiblingRepeaterItems) {
            return [];
        }

        $siblingValues = [];

        foreach ($this->getSiblingRepeaterItemStates($context) as $siblingState) {
            array_push($siblingValues, ...static::toRuleValues(is_array($siblingState) ? $siblingState : [$siblingState]));
        }

        $state = $context->get($this->getName());

        return array_values(array_diff(array_filter($siblingValues, static fn (string $value): bool => $value !== ''), static::toRuleValues(is_array($state) ? $state : [$state])));
    }
}

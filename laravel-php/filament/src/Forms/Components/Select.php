<?php

namespace Filament\Forms\Components;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Contracts\HasLabel;
use Filament\Expression;
use Filament\Forms\Components\Concerns\HasAffixes;
use Filament\Forms\Components\Concerns\ManagesOptions;
use Filament\Forms\Concerns\CanLimitItemCount;
use Filament\Forms\Rules\SelectValue;
use Filament\Forms\SelectOption;
use Filament\Html;
use Filament\Schemas\Method;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;
use UnitEnum;

/**
 * @phpstan-type SelectOptionData array{value: string, label: string | array{html: string, plain: string}, disabled?: bool}
 * @phpstan-type SelectOptionGroupData array{label: string, options: list<SelectOptionData>}
 */
class Select extends Field
{
    use CanLimitItemCount;
    use HasAffixes;
    use ManagesOptions;

    public const int MAX_LABELS = 100;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var array<array-key, mixed> | class-string<UnitEnum> | Expression<mixed> | Closure | null */
    protected array | string | Expression | Closure | null $options = null;

    /** @var class-string<UnitEnum> | Closure | null */
    protected string | Closure | null $enum = null;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isMultiple = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isSearchable = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isNative = true;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $loadingPlaceholder = null;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $canSelectPlaceholder = true;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $shouldSearchLabels = true;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $shouldSearchValues = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $canOptionLabelsWrap = true;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $noOptionsMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $noSearchResultsMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $searchPrompt = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $searchingMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $maxItemsMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $placeholder = null;

    protected int | Closure $searchDebounce = 1000;

    /** @var int | Expression<int> | Closure */
    protected int | Expression | Closure $optionsLimit = 50;

    protected ?Closure $getSearchResultsUsing = null;

    protected ?Closure $getOptionLabelsUsing = null;

    protected ?Closure $disableOptionWhen = null;

    protected bool $shouldDisableOptionsWhenSelectedInSiblingRepeaterItems = false;

    protected bool $hasDefault = false;

    public function getType(): string
    {
        return 'select';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && ! $this->hasCreateOptionActionFormSchema() && ! $this->hasEditOptionActionFormSchema() && $this->hasFixedItemSettings() && ($this->options instanceof Expression || is_string($this->options) || $this->options === null
            || (is_array($this->options) && array_all($this->options, static fn (mixed $option): bool => ! $option instanceof SelectOption || $option::class === SelectOption::class)));
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function native(bool | Expression | Closure $condition = true): static
    {
        $this->isNative = $condition;

        return $this;
    }

    public function isNative(Context $context): bool
    {
        return $this->evaluateBoolean($this->isNative, $context, 'native');
    }

    /** @param string | Expression<string> | Closure | null $loadingPlaceholder */
    public function loadingPlaceholder(string | Expression | Closure | null $loadingPlaceholder): static
    {
        $this->loadingPlaceholder = $loadingPlaceholder;

        return $this;
    }

    public function getLoadingPlaceholder(Context $context): ?string
    {
        return $this->evaluateText($this->loadingPlaceholder, $context, 'loadingPlaceholder');
    }

    public function dependsOnSiblingItems(): bool
    {
        return $this->shouldDisableOptionsWhenSelectedInSiblingRepeaterItems;
    }

    public function hasLocalItemDefault(): bool
    {
        if (! is_bool($this->isMultiple) || $this->fillUsing !== null) {
            return false;
        }

        return parent::hasLocalItemDefault()
            || (is_array($this->default) && array_is_list($this->default) && array_all($this->default, static fn (mixed $value): bool => is_scalar($value)));
    }

    /** @param array<array-key, string | Htmlable | array<array-key, string | Htmlable | SelectOption> | SelectOption> | Arrayable<array-key, mixed> | class-string<UnitEnum> | Expression<mixed> | Closure | null $options */
    public function options(array | Arrayable | string | Expression | Closure | null $options): static
    {
        $this->options = $options instanceof Arrayable ? $options->toArray() : $options;

        if (is_string($options)) {
            $this->enum($options);
        }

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
        $enum = $this->evaluate($this->enum, $context);

        if ($enum !== null && ! (is_string($enum) && enum_exists($enum))) {
            throw new LogicException('enum() must be an enum class name.');
        }

        return $enum;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function multiple(bool | Expression | Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    public function isMultiple(Context $context): bool
    {
        return $this->evaluateBoolean($this->isMultiple, $context);
    }

    public function default(mixed $state): static
    {
        $this->hasDefault = true;

        return parent::default($state);
    }

    public function getDefault(Context $context): mixed
    {
        return (! $this->hasDefault && $this->isMultiple($context))
            ? $this->fillValue($context, [])
            : parent::getDefault($context);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function searchable(bool | Expression | Closure $condition = true): static
    {
        $this->isSearchable = $condition;

        return $this;
    }

    public function searchDebounce(int | Closure $debounce): static
    {
        $this->searchDebounce = $debounce;

        return $this;
    }

    public function getSearchDebounce(Context $context): int
    {
        $milliseconds = $context->prop('searchDebounce', $this->searchDebounce, $this);

        if (! is_int($milliseconds) || $milliseconds < 0) {
            throw new LogicException('searchDebounce() must be a non-negative integer number of milliseconds.');
        }

        return $milliseconds;
    }

    /** @param int | Expression<int> | Closure $limit */
    public function optionsLimit(int | Expression | Closure $limit): static
    {
        $this->optionsLimit = $limit;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function searchLabels(bool | Expression | Closure $condition = true): static
    {
        $this->shouldSearchLabels = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function searchValues(bool | Expression | Closure $condition = true): static
    {
        $this->shouldSearchValues = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function selectablePlaceholder(bool | Expression | Closure $condition = true): static
    {
        $this->canSelectPlaceholder = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function wrapOptionLabels(bool | Expression | Closure $condition = true): static
    {
        $this->canOptionLabelsWrap = $condition;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function noOptionsMessage(string | Expression | Closure | null $message): static
    {
        $this->noOptionsMessage = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function noSearchResultsMessage(string | Expression | Closure | null $message): static
    {
        $this->noSearchResultsMessage = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function searchPrompt(string | Expression | Closure | null $message): static
    {
        $this->searchPrompt = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function searchingMessage(string | Expression | Closure | null $message): static
    {
        $this->searchingMessage = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function maxItemsMessage(string | Expression | Closure | null $message): static
    {
        $this->maxItemsMessage = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $placeholder */
    public function placeholder(string | Expression | Closure | null $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function getSearchResultsUsing(?Closure $callback): static
    {
        $this->getSearchResultsUsing = $callback;

        return $this;
    }

    public function getOptionLabelsUsing(?Closure $callback): static
    {
        $this->getOptionLabelsUsing = $callback;

        return $this;
    }

    public function disableOptionWhen(?Closure $callback): static
    {
        $this->disableOptionWhen = $callback;

        return $this;
    }

    /**
     * Inside a repeater item, choosing an option removes it from the same select in the repeater's other items.
     * Also makes the select `distinct()` and `live()`.
     */
    public function fixIndistinctState(bool | Closure $condition = true): static
    {
        $this->distinct($condition);
        $this->live($condition);

        $this->afterStateUpdated(static function (Select $component, Context $context, mixed $state) use ($condition): void {
            if (! $context->evaluateBoolean($condition, $component)) {
                return;
            }

            $values = static::toRuleValues(is_array($state) ? $state : [$state]);
            $values = array_filter($values, static fn (string $value): bool => $value !== '');

            if ($values === []) {
                return;
            }

            foreach ($component->getSiblingRepeaterItemStates($context) as $path => $siblingState) {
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

        return $this;
    }

    /**
     * Inside a repeater item, disables options chosen in the same select in the repeater's other items.
     * Also makes the select `distinct()` and `live()`. Works alongside `disableOptionWhen()`.
     */
    public function disableOptionsWhenSelectedInSiblingRepeaterItems(): static
    {
        $this->distinct();
        $this->live();
        $this->shouldDisableOptionsWhenSelectedInSiblingRepeaterItems = true;

        return $this;
    }

    public function searchesServer(): bool
    {
        return $this->getSearchResultsUsing !== null;
    }

    public function validate(): void
    {
        if (($this->getSearchResultsUsing === null) !== ($this->getOptionLabelsUsing === null)) {
            throw new LogicException('A select must configure getSearchResultsUsing() and getOptionLabelsUsing() together; the label callback validates chosen values.');
        }

        if (is_string($this->enum) && ! enum_exists($this->enum)) {
            throw new LogicException('enum() must be an enum class name.');
        }

        if (is_int($this->searchDebounce) && $this->searchDebounce < 0) {
            throw new LogicException('searchDebounce() must be a non-negative integer number of milliseconds.');
        }

        $this->validateItemCountConfiguration();

        if (is_int($this->optionsLimit) && $this->optionsLimit < 1) {
            throw new LogicException('optionsLimit() must be a positive integer.');
        }

        if (is_array($this->options)) {
            $this->normalizeOptions($this->options);
        }
    }

    /** @return list<SelectOptionData | SelectOptionGroupData> */
    public function getOptions(Context $context): array
    {
        $isolated = clone $context;
        $isolated->state = clone $context->state;
        $options = $this->evaluate($this->options, $isolated) ?? $this->getEnum($context);

        return $this->applyOptionDisabling($context, $this->normalizeOptions($options));
    }

    /**
     * @param  list<string>  $values
     * @return list<SelectOptionData>
     */
    public function resolveOptions(Context $context, array $values): array
    {
        if (! $this->searchesServer()) {
            return static::flattenOptions($this->getOptions($context));
        }

        if ($values === []) {
            return [];
        }

        $isolated = clone $context;
        $isolated->state = clone $context->state;
        $options = static::flattenOptions($this->normalizeOptions($this->evaluate($this->getOptionLabelsUsing, $isolated, ['values' => $values])));
        $requested = array_fill_keys($values, true);
        $matched = [];

        foreach ($options as $option) {
            $value = $option['value'];

            if (! isset($requested[$value])) {
                continue;
            }

            if (isset($matched[$value]) && $matched[$value] !== $option) {
                throw new LogicException('The select label callback returned conflicting options for the same value.');
            }
            $matched[$value] = $option;
        }

        $ordered = [];

        foreach ($values as $value) {
            if (isset($matched[$value])) {
                $ordered[] = $matched[$value];
            }
        }

        return $this->disableOptions($context, $ordered, $this->getSiblingRepeaterItemValues($context));
    }

    /**
     * The values of the enum's cases, or `null` without `enum()`.
     *
     * @return list<string> | null
     */
    public function getEnumValues(Context $context): ?array
    {
        $enum = $this->getEnum($context);

        return $enum === null ? null : array_map(static::getEnumCaseValue(...), $enum::cases());
    }

    protected static function getEnumCaseValue(UnitEnum $case): string
    {
        return $case instanceof BackedEnum ? (string) $case->value : $case->name;
    }

    /**
     * @param  list<SelectOptionData | SelectOptionGroupData>  $options
     * @return list<SelectOptionData | SelectOptionGroupData>
     */
    protected function applyOptionDisabling(Context $context, array $options): array
    {
        $siblingValues = $this->getSiblingRepeaterItemValues($context);

        return array_map(fn (array $option): array => array_key_exists('options', $option)
            ? ['label' => $option['label'], 'options' => $this->disableOptions($context, $option['options'], $siblingValues)]
            : $this->disableOptions($context, [$option], $siblingValues)[0], $options);
    }

    /**
     * @param  list<SelectOptionData>  $options
     * @param  list<string>  $siblingValues
     * @return list<SelectOptionData>
     */
    protected function disableOptions(Context $context, array $options, array $siblingValues): array
    {
        if ($this->disableOptionWhen === null && $siblingValues === []) {
            return $options;
        }

        foreach ($options as &$option) {
            if ($option['disabled'] ?? false) {
                continue;
            }

            if (in_array($option['value'], $siblingValues, strict: true)) {
                $option['disabled'] = true;

                continue;
            }

            if ($this->disableOptionWhen === null) {
                continue;
            }

            $isolated = clone $context;
            $isolated->state = clone $context->state;

            $label = $option['label'];

            if ($this->evaluate($this->disableOptionWhen, $isolated, ['value' => $option['value'], 'label' => is_string($label) ? $label : $label['plain']])) {
                $option['disabled'] = true;
            }
        }

        return $options;
    }

    /**
     * The values chosen in the select in its repeater's other items, except this item's own, when `disableOptionsWhenSelectedInSiblingRepeaterItems()` is on.
     *
     * @return list<string>
     */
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

    /**
     * @param  list<SelectOptionData | SelectOptionGroupData>  $options
     * @return list<SelectOptionData>
     */
    public static function flattenOptions(array $options): array
    {
        $flat = [];

        foreach ($options as $option) {
            if (array_key_exists('options', $option)) {
                array_push($flat, ...$option['options']);
            } else {
                $flat[] = $option;
            }
        }

        return $flat;
    }

    /**
     * @param  list<SelectOptionData>  $options
     * @return array<string, string | array{html: string, plain: string}>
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

    public function toBrowser(Context $context, mixed $value): mixed
    {
        if (! $this->isMultiple($context)) {
            return $this->toText(is_array($value) && array_is_list($value) ? ($value[0] ?? null) : $value);
        }

        return $this->toMultiple($value);
    }

    /** @return list<mixed> */
    private function toMultiple(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $values = is_array($value) && array_is_list($value) ? $value : [$value];
        $seen = [];
        $result = [];

        foreach ($values as $value) {
            $value = $this->toText($value);

            if (is_string($value)) {
                if (isset($seen[$value])) {
                    continue;
                }
                $seen[$value] = true;
            }
            $result[] = $value;
        }

        return $result;
    }

    protected function toText(mixed $value): mixed
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            $value instanceof UnitEnum => static::getEnumCaseValue($value),
            default => $value,
        };
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return match (true) {
            $value === null && $this->isMultiple($context) => [],
            $value === '' && ! $this->isMultiple($context) => null,
            default => $value,
        };
    }

    protected function getTypeRules(Context $context): array
    {
        return [app(SelectValue::class, ['select' => $this, 'context' => $context])];
    }

    public function getMethods(): array
    {
        if (! $this->searchesServer()) {
            return parent::getMethods();
        }

        return [...parent::getMethods(), 'search' => Method::make(function (Context $context, array $arguments): array {
            if (! isset($arguments['search']) || ! is_string($arguments['search'])) {
                throw ValidationException::withMessages(['arguments.search' => 'The search field is required.']);
            }

            $isolated = clone $context;
            $isolated->state = clone $context->state;

            return $this->applyOptionDisabling($context, $this->normalizeOptions($this->evaluate($this->getSearchResultsUsing, $isolated, ['search' => $arguments['search']])));
        })];
    }

    public function getProps(Context $context): array
    {
        $options = $this->getOptions($context);
        $value = $context->get($this->getName());
        $values = is_array($value) && array_is_list($value) ? array_filter($value, is_string(...)) : (is_string($value) && $value !== '' ? [$value] : []);
        $values = array_slice(array_values(array_unique($values)), 0, static::MAX_LABELS);
        $selectedOptions = $this->searchesServer() ? $this->resolveOptions($context, $values) : static::flattenOptions($options);
        $labels = $this->getEnabledLabels($selectedOptions);

        foreach ($selectedOptions as $option) {
            $labels[$option['value']] ??= $option['label'];
        }
        $optionLabels = [];

        foreach ($values as $value) {
            if (isset($labels[$value])) {
                $optionLabels[$value] = $labels[$value];
            } elseif ($this->searchesServer()) {
                // Override any label remembered from an earlier search.
                $optionLabels[$value] = $value;
            }
        }

        $optionsLimit = $context->prop('optionsLimit', $this->optionsLimit, $this);

        if (! is_int($optionsLimit) || $optionsLimit < 1) {
            throw new LogicException('optionsLimit() must be a positive integer.');
        }

        if ($this->disableOptionWhen === null && (! $this->shouldDisableOptionsWhenSelectedInSiblingRepeaterItems) && $this->options instanceof Expression) {
            $context->prop('options', $this->options, $this);
        }

        return [
            ...parent::getProps($context),
            // As in Classic, a disabled select has no default placeholder.
            'placeholder' => $this->placeholder === null
                ? ($this->isDisabled($context) ? null : 'Select an option')
                : $this->evaluateText($this->placeholder, $context, 'placeholder'),
            ...$this->getAffixProps($context),
            'native' => $this->isNative($context),
            'loadingPlaceholder' => $this->getLoadingPlaceholder($context),
            ...($this->hasCreateOptionActionFormSchema() || $this->hasEditOptionActionFormSchema() ? ['managesOptions' => true] : []),
            'multiple' => $this->evaluateBoolean($this->isMultiple, $context, 'multiple'),
            'searchable' => $this->searchesServer() || $this->evaluateBoolean($this->isSearchable, $context, 'searchable'),
            'searchesServer' => $this->searchesServer(),
            'options' => $options,
            'optionLabels' => (object) $optionLabels,
            'searchDebounce' => $this->getSearchDebounce($context),
            'optionsLimit' => $optionsLimit,
            'searchLabels' => $this->evaluateBoolean($this->shouldSearchLabels, $context, 'searchLabels'),
            'searchValues' => $this->evaluateBoolean($this->shouldSearchValues, $context, 'searchValues'),
            'wrapOptionLabels' => $this->evaluateBoolean($this->canOptionLabelsWrap, $context, 'wrapOptionLabels'),
            ...$this->getItemCountProps($context),
            'maxItemsMessage' => $this->evaluateMessage($this->maxItemsMessage, 'Only :count can be selected.', $context, 'maxItemsMessage'),
            'selectablePlaceholder' => $this->evaluateBoolean($this->canSelectPlaceholder, $context, 'selectablePlaceholder'),
            'noOptionsMessage' => $this->evaluateMessage($this->noOptionsMessage, 'No options available.', $context, 'noOptionsMessage'),
            'noSearchResultsMessage' => $this->evaluateMessage($this->noSearchResultsMessage, 'No options match your search.', $context, 'noSearchResultsMessage'),
            'searchPrompt' => $this->evaluateMessage($this->searchPrompt, 'Start typing to search', $context, 'searchPrompt'),
            'searchingMessage' => $this->evaluateMessage($this->searchingMessage, 'Searching...', $context, 'searchingMessage'),
        ];
    }

    /**
     * Classic's English default stands in for a message that's unset or blank.
     *
     * @param  string | Expression<string> | Closure | null  $message
     */
    protected function evaluateMessage(string | Expression | Closure | null $message, string $default, Context $context, string $name): string
    {
        $text = $this->evaluateText($message instanceof Expression ? $message->orIfBlank($default) : $message, $context, $name);

        return trim($text ?? '') === '' ? $default : $text;
    }

    /**
     * Options as the wire sends them: value-to-label arrays, `SelectOption` instances, option records,
     * an enum class, or groups of any of these under a label.
     *
     * @return list<SelectOptionData | SelectOptionGroupData>
     */
    protected function normalizeOptions(mixed $options): array
    {
        if ($options === null) {
            return [];
        }

        if (is_string($options) && enum_exists($options)) {
            return array_map(static fn (UnitEnum $case): array => [
                'value' => static::getEnumCaseValue($case),
                'label' => ($case instanceof HasLabel ? $case->getLabel() : null) ?? $case->name,
            ], $options::cases());
        }

        if ($options instanceof Arrayable) {
            $options = $options->toArray();
        }

        if (! is_array($options)) {
            throw new LogicException('Select options must be a value-to-label array, a list of SelectOption instances or an enum class. Expressions must return a list of options.');
        }

        $result = [];

        foreach ($options as $value => $option) {
            if ($option instanceof SelectOption) {
                $option = $option->jsonSerialize();
            } elseif ($option instanceof stdClass) {
                $option = (array) $option;
            } elseif (is_array($option) && ! is_array($option['options'] ?? null)) {
                // In a named group, `value` and `label` are ordinary option values. Lists may contain option records.
                $isRecord = isset($option['value'], $option['label']) && (is_bool($option['disabled'] ?? null) || (is_int($value) && count($option) === 2));

                if (! $isRecord) {
                    $option = ['label' => (string) $value, 'options' => $option];
                }
            }

            if (! (is_array($option) && array_key_exists('options', $option))) {
                $result[] = $this->normalizeOption($value, $option);

                continue;
            }

            if (! is_string($option['label'] ?? null) || ! is_array($option['options'])) {
                throw new LogicException('A select option group must have a string label and a list of options.');
            }

            $groupOptions = [];

            foreach ($option['options'] as $groupValue => $groupOption) {
                $groupOptions[] = $this->normalizeOption($groupValue, $groupOption);
            }

            $result[] = ['label' => $option['label'], 'options' => $groupOptions];
        }

        return $result;
    }

    /** @return SelectOptionData */
    protected function normalizeOption(int | string $value, mixed $option): array
    {
        if ($option instanceof SelectOption) {
            $option = $option->jsonSerialize();
        } elseif ($option instanceof stdClass) {
            $option = (array) $option;
        } elseif (is_string($option) || $option instanceof Htmlable) {
            $option = ['value' => (string) $value, 'label' => $option];
        }

        if (! is_array($option) || ! is_string($option['value'] ?? null) || (isset($option['disabled']) && ! is_bool($option['disabled']))) {
            throw new LogicException('Each select option must have a string value and an optional boolean disabled flag. Groups cannot contain groups.');
        }

        $label = $option['label'] ?? null;

        if ($label instanceof stdClass) {
            $label = (array) $label;
        }

        if (is_string($label) || $label instanceof Htmlable) {
            $label = Html::content($label);
        } elseif (is_array($label) && is_string($label['html'] ?? null) && is_string($label['plain'] ?? null)) {
            $label = ['html' => $label['html'], 'plain' => $label['plain']];
        } else {
            throw new LogicException('Each select option must have a text or HTML label.');
        }

        return ['value' => $option['value'], 'label' => $label, ...(($option['disabled'] ?? false) ? ['disabled' => true] : [])];
    }
}

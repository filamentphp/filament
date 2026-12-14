<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Concerns\CanLimitItemCount;
use Filament\Forms\Rules\SelectValue;
use Filament\Forms\SelectOption;
use Filament\Schemas\Method;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

class Select extends Field
{
    use CanLimitItemCount;

    public const int MAX_LABELS = 100;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var array<array-key, string | SelectOption> | Expression<mixed> | Closure */
    protected array | Expression | Closure $options = [];

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isMultiple = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isSearchable = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isClearable = true;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $noOptionsMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $noSearchResultsMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $searchPrompt = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $searchingMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $searchFailedMessage = null;

    /** @var array<string, string> | Expression<mixed> | Closure | null */
    protected array | Expression | Closure | null $searchResultsMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $searchPlaceholder = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $searchInputLabel = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $removeOptionActionLabel = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $clearActionLabel = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $maxItemsMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $placeholder = null;

    protected int | Closure $searchDebounce = 300;

    /** @var int | Expression<int> | Closure | null */
    protected int | Expression | Closure | null $optionsLimit = null;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isSearchCaseSensitive = false;

    protected ?Closure $searchOptionsUsing = null;

    protected ?Closure $resolveOptionsUsing = null;

    protected ?Closure $disableOptionWhen = null;

    protected bool $hasDefault = false;

    public function getType(): string
    {
        return 'select';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings() && ($this->options instanceof Expression
            || (is_array($this->options) && array_all($this->options, static fn (mixed $option): bool => ! $option instanceof SelectOption || $option::class === SelectOption::class)));
    }

    public function hasLocalItemDefault(): bool
    {
        if (! is_bool($this->isMultiple) || $this->fillUsing !== null) {
            return false;
        }

        return parent::hasLocalItemDefault()
            || (is_array($this->default) && array_is_list($this->default) && array_all($this->default, static fn (mixed $value): bool => is_scalar($value)));
    }

    /** @param array<array-key, string | SelectOption> | Expression<mixed> | Closure $options */
    public function options(array | Expression | Closure $options): static
    {
        $this->options = $options;

        return $this;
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

    public function default(mixed $value): static
    {
        $this->hasDefault = true;

        return parent::default($value);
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

    public function searchDebounce(int | Closure $milliseconds): static
    {
        $this->searchDebounce = $milliseconds;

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

    /** @param int | Expression<int> | Closure | null $limit */
    public function optionsLimit(int | Expression | Closure | null $limit): static
    {
        $this->optionsLimit = $limit;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function caseSensitiveSearch(bool | Expression | Closure $condition = true): static
    {
        $this->isSearchCaseSensitive = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function clearable(bool | Expression | Closure $condition = true): static
    {
        $this->isClearable = $condition;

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
    public function searchFailedMessage(string | Expression | Closure | null $message): static
    {
        $this->searchFailedMessage = $message;

        return $this;
    }

    /** @param array<string, string> | Expression<mixed> | Closure | null $message */
    public function searchResultsMessage(array | Expression | Closure | null $message): static
    {
        $this->searchResultsMessage = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $placeholder */
    public function searchPlaceholder(string | Expression | Closure | null $placeholder): static
    {
        $this->searchPlaceholder = $placeholder;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function searchInputLabel(string | Expression | Closure | null $label): static
    {
        $this->searchInputLabel = $label;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function removeOptionActionLabel(string | Expression | Closure | null $label): static
    {
        $this->removeOptionActionLabel = $label;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function clearActionLabel(string | Expression | Closure | null $label): static
    {
        $this->clearActionLabel = $label;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function maxItemsMessage(string | Expression | Closure | null $message): static
    {
        $this->maxItemsMessage = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $text */
    public function placeholder(string | Expression | Closure | null $text): static
    {
        $this->placeholder = $text;

        return $this;
    }

    public function searchOptionsUsing(Closure $callback): static
    {
        $this->searchOptionsUsing = $callback;

        return $this;
    }

    public function resolveOptionsUsing(Closure $callback): static
    {
        $this->resolveOptionsUsing = $callback;

        return $this;
    }

    public function disableOptionWhen(?Closure $callback): static
    {
        $this->disableOptionWhen = $callback;

        return $this;
    }

    public function searchesServer(): bool
    {
        return $this->searchOptionsUsing !== null;
    }

    public function validate(): void
    {
        if (($this->searchOptionsUsing === null) !== ($this->resolveOptionsUsing === null)) {
            throw new LogicException('A select must configure searchOptionsUsing() and resolveOptionsUsing() together; the resolver validates chosen values.');
        }

        if (is_int($this->searchDebounce) && $this->searchDebounce < 0) {
            throw new LogicException('searchDebounce() must be a non-negative integer number of milliseconds.');
        }

        $this->validateItemCountConfiguration();

        if (is_int($this->optionsLimit) && $this->optionsLimit < 1) {
            throw new LogicException('optionsLimit() must be a positive integer, or null for every match.');
        }

        if (is_array($this->searchResultsMessage) && $this->searchResultsMessage !== []) {
            if (array_diff(array_keys($this->searchResultsMessage), ['zero', 'one', 'two', 'few', 'many', 'other', 'locale']) !== []) {
                throw new LogicException('searchResultsMessage() only supports the plural categories zero, one, two, few, many and other, and optional locale metadata.');
            }

            if (! array_key_exists('other', $this->searchResultsMessage)) {
                throw new LogicException('searchResultsMessage() requires an "other" form.');
            }
        }
    }

    /** @return list<array{value: string, label: string, disabled?: bool}> */
    public function getOptions(Context $context): array
    {
        $isolated = clone $context;
        $isolated->state = clone $context->state;

        return $this->applyOptionDisabling($context, $this->normalizeOptions($this->evaluate($this->options, $isolated)));
    }

    /**
     * @param  list<string>  $values
     * @return list<array{value: string, label: string, disabled?: bool}>
     */
    public function resolveOptions(Context $context, array $values): array
    {
        if (! $this->searchesServer()) {
            return $this->getOptions($context);
        }

        if ($values === []) {
            return [];
        }

        $isolated = clone $context;
        $isolated->state = clone $context->state;
        $options = $this->normalizeOptions($this->evaluate($this->resolveOptionsUsing, $isolated, ['values' => $values]));
        $requested = array_fill_keys($values, true);
        $matched = [];

        foreach ($options as $option) {
            $value = $option['value'];

            if (! isset($requested[$value])) {
                continue;
            }

            if (isset($matched[$value]) && $matched[$value] !== $option) {
                throw new LogicException('The select resolver returned conflicting options for the same value.');
            }
            $matched[$value] = $option;
        }

        $ordered = [];

        foreach ($values as $value) {
            if (isset($matched[$value])) {
                $ordered[] = $matched[$value];
            }
        }

        return $this->applyOptionDisabling($context, $ordered);
    }

    /**
     * @param  list<array{value: string, label: string, disabled?: bool}>  $options
     * @return list<array{value: string, label: string, disabled?: bool}>
     */
    protected function applyOptionDisabling(Context $context, array $options): array
    {
        if ($this->disableOptionWhen === null) {
            return $options;
        }

        foreach ($options as &$option) {
            if ($option['disabled'] ?? false) {
                continue;
            }

            $isolated = clone $context;
            $isolated->state = clone $context->state;

            if ($this->evaluate($this->disableOptionWhen, $isolated, ['value' => $option['value'], 'label' => $option['label']])) {
                $option['disabled'] = true;
            }
        }

        return $options;
    }

    /**
     * @param  list<array{value: string, label: string, disabled?: bool}>  $options
     * @return array<string, string>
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

            return $this->applyOptionDisabling($context, $this->normalizeOptions($this->evaluate($this->searchOptionsUsing, $isolated, ['search' => $arguments['search']])));
        })];
    }

    public function getProps(Context $context): array
    {
        $options = $this->getOptions($context);
        $value = $context->get($this->getName());
        $values = is_array($value) && array_is_list($value) ? array_filter($value, is_string(...)) : (is_string($value) && $value !== '' ? [$value] : []);
        $values = array_slice(array_values(array_unique($values)), 0, static::MAX_LABELS);
        $selectedOptions = $this->searchesServer() ? $this->resolveOptions($context, $values) : $options;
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

        if ($optionsLimit !== null && ! is_int($optionsLimit)) {
            throw new LogicException('optionsLimit() must be a positive integer, or null for every match.');
        }

        // A callback or expression without a positive limit shows every match, as `null` does.
        $optionsLimit = $optionsLimit !== null && $optionsLimit > 0 ? $optionsLimit : null;

        if ($this->disableOptionWhen === null && $this->options instanceof Expression) {
            $context->prop('options', $this->options, $this);
        }

        $searchResultsMessage = $context->prop('searchResultsMessage', $this->searchResultsMessage, $this);

        if ($searchResultsMessage instanceof stdClass) {
            $searchResultsMessage = (array) $searchResultsMessage;
        }

        if ($searchResultsMessage !== null && (! is_array($searchResultsMessage) || array_any($searchResultsMessage, static fn (mixed $form): bool => ! is_string($form)))) {
            throw new LogicException('searchResultsMessage() must return a map of plural categories to strings.');
        }

        return [
            ...parent::getProps($context),
            'placeholder' => $this->evaluateText($this->placeholder, $context, 'placeholder'),
            'multiple' => $this->evaluateBoolean($this->isMultiple, $context, 'multiple'),
            'searchable' => $this->searchesServer() || $this->evaluateBoolean($this->isSearchable, $context, 'searchable'),
            'searchesServer' => $this->searchesServer(),
            'options' => $options,
            'optionLabels' => (object) $optionLabels,
            'searchDebounce' => $this->getSearchDebounce($context),
            'optionsLimit' => $optionsLimit,
            'caseSensitiveSearch' => $this->evaluateBoolean($this->isSearchCaseSensitive, $context, 'caseSensitiveSearch'),
            ...$this->getItemCountProps($context),
            'maxItemsMessage' => $this->evaluateText($this->maxItemsMessage, $context, 'maxItemsMessage'),
            'clearable' => $this->evaluateBoolean($this->isClearable, $context, 'clearable'),
            'noOptionsMessage' => $this->evaluateText($this->noOptionsMessage, $context, 'noOptionsMessage'),
            'noSearchResultsMessage' => $this->evaluateText($this->noSearchResultsMessage, $context, 'noSearchResultsMessage'),
            'searchPrompt' => $this->evaluateText($this->searchPrompt, $context, 'searchPrompt'),
            'searchingMessage' => $this->evaluateText($this->searchingMessage, $context, 'searchingMessage'),
            'searchFailedMessage' => $this->evaluateText($this->searchFailedMessage, $context, 'searchFailedMessage'),
            'searchResultsMessage' => $searchResultsMessage === null || $searchResultsMessage === [] ? null : (object) $searchResultsMessage,
            'searchPlaceholder' => $this->evaluateText($this->searchPlaceholder, $context, 'searchPlaceholder'),
            'searchInputLabel' => $this->evaluateText($this->searchInputLabel, $context, 'searchInputLabel'),
            'removeOptionActionLabel' => $this->evaluateText($this->removeOptionActionLabel, $context, 'removeOptionActionLabel'),
            'clearActionLabel' => $this->evaluateText($this->clearActionLabel, $context, 'clearActionLabel'),
        ];
    }

    /** @return list<array{value: string, label: string, disabled?: bool}> */
    protected function normalizeOptions(mixed $options): array
    {
        if (! is_array($options)) {
            throw new LogicException('Select options must be a value-to-label array or a list of SelectOption instances. Expressions must return a list of options.');
        }

        $result = [];

        foreach ($options as $value => $option) {
            if ($option instanceof SelectOption) {
                $option = $option->jsonSerialize();
            } elseif ($option instanceof stdClass) {
                $option = (array) $option;
            } elseif (is_string($option)) {
                $option = ['value' => (string) $value, 'label' => $option];
            }

            if (! is_array($option) || ! is_string($option['value'] ?? null) || ! is_string($option['label'] ?? null) || (isset($option['disabled']) && ! is_bool($option['disabled']))) {
                throw new LogicException('Each select option must have a string value and label, and an optional boolean disabled flag.');
            }

            $result[] = ['value' => $option['value'], 'label' => $option['label'], ...(($option['disabled'] ?? false) ? ['disabled' => true] : [])];
        }

        return $result;
    }
}

<?php

namespace Filament\Forms\Components;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Contracts\HasLabel;
use Filament\Expression;
use Filament\Forms\Rules\SelectValue;
use Filament\Forms\SelectOption;
use Filament\Schema;
use Filament\Schema\Method;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;
use WeakMap;

class Select extends Field
{
    public const int MAX_LABELS = 100;

    /** @var array<array-key, string | SelectOption | BackedEnum> | class-string<BackedEnum> | Expression<mixed> | Closure */
    protected array | string | Expression | Closure $options = [];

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
    protected string | Expression | Closure | null $placeholder = null;

    protected ?Closure $searchOptionsUsing = null;

    protected ?Closure $resolveOptionsUsing = null;

    protected ?Closure $disableOptionWhen = null;

    /**
     * The options each submission resolved for its chosen values, by request, then by container and values, which its validation reuses, so a resolver runs once per submission.
     *
     * @var WeakMap<object, array<string, list<array{value: string, label: string, disabled?: bool, submitted?: mixed}>>> | null
     */
    protected ?WeakMap $submittedOptions = null;

    public function getType(): string
    {
        return 'select';
    }

    public function schema(array | Schema | Closure $components): static
    {
        if ($components instanceof Closure || Schema::from($components)->getComponents() !== []) {
            throw new LogicException('A select cannot contain child components. Put them in a section.');
        }

        return parent::schema($components);
    }

    /** @param array<array-key, string | SelectOption | BackedEnum> | class-string<BackedEnum> | Expression<mixed> | Closure $options */
    public function options(array | string | Expression | Closure $options): static
    {
        $this->options = $options;

        return $this;
    }

    public function boolean(string $trueLabel, string $falseLabel): static
    {
        return $this->options([SelectOption::make(true, $trueLabel), SelectOption::make(false, $falseLabel)]);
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

    /** @param bool | Expression<bool> | Closure $condition */
    public function searchable(bool | Expression | Closure $condition = true): static
    {
        $this->isSearchable = $condition;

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

        if ($this->isMultiple === true && $this->default !== null && ! ($this->default instanceof Closure) && ! ($this->default instanceof Expression) && $this->default !== '') {
            throw new LogicException('A multiple select does not support default(); fill the form instead.');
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

    public function getDefault(Context $context): mixed
    {
        return $this->isMultiple($context) ? $this->fillValue($context, []) : parent::getDefault($context);
    }

    /** @return list<array{value: string, label: string, disabled?: bool, submitted?: mixed}> */
    public function getOptions(Context $context): array
    {
        $isolated = clone $context;
        $isolated->state = clone $context->state;

        return $this->searchesServer() ? [] : $this->applyOptionDisabling($context, $this->normalizeOptions($this->evaluate($this->options, $isolated)));
    }

    /**
     * @param  list<string>  $values
     * @return list<array{value: string, label: string, disabled?: bool, submitted?: mixed}>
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
     * @param  list<array{value: string, label: string, disabled?: bool, submitted?: mixed}>  $options
     * @return list<array{value: string, label: string, disabled?: bool, submitted?: mixed}>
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
     * @param  list<array{value: string, label: string, disabled?: bool, submitted?: mixed}>  $options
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
        return is_scalar($value) || $value instanceof BackedEnum ? SelectOption::toText($value) : $value;
    }

    /** The browser's value as one shape: an empty list for a multiple select it holds as `null`, and `null` for a single select without a value. */
    public function toShape(Context $context, mixed $value): mixed
    {
        return match (true) {
            $value === null && $this->isMultiple($context) => [],
            $value === '' && ! $this->isMultiple($context) => null,
            default => $value,
        };
    }

    /** Each chosen value submits its option's value, such as `true` for `'true'` or an enum case, and a value that isn't an option's stays as it is. */
    public function toSubmitted(Context $context, mixed $value): mixed
    {
        $value = $this->toShape($context, $value);
        $isList = is_array($value) && array_is_list($value);
        $values = $isList ? $value : [$value];

        // Validation rejects these without resolving options.
        if ($values === [] || array_any($values, static fn (mixed $item): bool => ! is_string($item))) {
            return $value;
        }

        /** @var list<string> $values */
        if (count(array_unique($values)) !== count($values) || ($this->searchesServer() && count($values) > static::MAX_LABELS)) {
            return $value;
        }

        $options = $this->rememberOptions($context, $values);
        $submitted = [];

        // The first enabled option with a value gives it, as it gives its label. Disabled options keep their values too, since validation rejects them.
        foreach ([true, false] as $enabledOnly) {
            foreach ($options as $option) {
                if (array_key_exists($option['value'], $submitted) || ($enabledOnly && ($option['disabled'] ?? false))) {
                    continue;
                }

                $submitted[$option['value']] = array_key_exists('submitted', $option) ? $option['submitted'] : $option['value'];
            }
        }

        $converted = array_map(static fn (string $item): mixed => array_key_exists($item, $submitted) ? $submitted[$item] : $item, $values);

        return $isList ? $converted : $converted[0];
    }

    /**
     * The options for the chosen `$values`, resolved once per request for the field's container.
     *
     * @param  list<string>  $values
     * @return list<array{value: string, label: string, disabled?: bool, submitted?: mixed}>
     *
     * @internal
     */
    public function rememberOptions(Context $context, array $values): array
    {
        $this->submittedOptions ??= new WeakMap;
        $key = $context->getContainer() . "\0" . implode("\0", $values);
        $remembered = $this->submittedOptions[$context->request] ?? [];

        if (! array_key_exists($key, $remembered)) {
            $remembered[$key] = $this->resolveOptions($context, $values);
            $this->submittedOptions[$context->request] = $remembered;
        }

        return $remembered[$key];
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

            return $this->toBrowserOptions($this->applyOptionDisabling($context, $this->normalizeOptions($this->evaluate($this->searchOptionsUsing, $isolated, ['search' => $arguments['search']]))));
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
            }
        }

        if (! $this->searchesServer() && $this->disableOptionWhen === null && $this->options instanceof Expression) {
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
            'options' => $this->toBrowserOptions($options),
            'optionLabels' => (object) $optionLabels,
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

    /** @return list<array{value: string, label: string, disabled?: bool, submitted?: mixed}> */
    protected function normalizeOptions(mixed $options): array
    {
        if (is_string($options) && is_subclass_of($options, BackedEnum::class)) {
            $options = $options::cases();
        }

        if (! is_array($options)) {
            throw new LogicException('Select options must be a value-to-label array, a list of SelectOption instances or backed enum cases, or a backed enum class. Expressions must return a list of options.');
        }

        $result = [];

        foreach ($options as $value => $option) {
            if ($option instanceof BackedEnum) {
                $option = SelectOption::make($option, $option instanceof HasLabel ? $option->getLabel() : $option->name);
            }

            if ($option instanceof SelectOption) {
                $submitted = $option->getValue();
                $option = $option->jsonSerialize();

                if ($submitted !== $option['value']) {
                    $option['submitted'] = $submitted;
                }

                $result[] = $option;

                continue;
            }

            if ($option instanceof stdClass) {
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

    /**
     * The options as the browser receives them, without the values the form submits for them.
     *
     * @param  list<array{value: string, label: string, disabled?: bool, submitted?: mixed}>  $options
     * @return list<array{value: string, label: string, disabled?: bool}>
     */
    protected function toBrowserOptions(array $options): array
    {
        return array_map(static function (array $option): array {
            unset($option['submitted']);

            return $option;
        }, $options);
    }
}

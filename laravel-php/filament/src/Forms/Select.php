<?php

namespace Filament\Laravel\Forms;

use Closure;
use Filament\Laravel\Context;
use Filament\Laravel\Expression;
use Filament\Laravel\Forms\Rules\SelectValue;
use Filament\Laravel\Method;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

class Select extends Field
{
    public const int MAX_LABELS = 100;

    /** @var array<array-key, string | SelectOption> | Expression<mixed> | Closure */
    protected array | Expression | Closure $options = [];

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isMultiple = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isSearchable = false;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $placeholder = null;

    protected ?Closure $searchUsing = null;

    /** @var Closure(mixed ...): (string | null) | null */
    protected ?Closure $optionLabelUsing = null;

    public function getType(): string
    {
        return 'select';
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

    /** @param bool | Expression<bool> | Closure $condition */
    public function searchable(bool | Expression | Closure $condition = true): static
    {
        $this->isSearchable = $condition;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $text */
    public function placeholder(string | Expression | Closure | null $text): static
    {
        $this->placeholder = $text;

        return $this;
    }

    public function searchUsing(Closure $callback): static
    {
        $this->searchUsing = $callback;

        return $this;
    }

    public function optionLabelUsing(Closure $callback): static
    {
        $this->optionLabelUsing = $callback;

        return $this;
    }

    public function searchesServer(): bool
    {
        return $this->searchUsing !== null;
    }

    public function validate(): void
    {
        if (($this->searchUsing === null) !== ($this->optionLabelUsing === null)) {
            throw new LogicException('A select must configure searchUsing() and optionLabelUsing() together; the label callback validates chosen values.');
        }

        if ($this->isMultiple === true && $this->default !== null && ! ($this->default instanceof Closure) && ! ($this->default instanceof Expression) && $this->default !== '') {
            throw new LogicException('A multiple select does not support default(); fill the form instead.');
        }
    }

    public function getDefault(Context $context): mixed
    {
        return $this->isMultiple($context) ? $this->fillValue($context, []) : parent::getDefault($context);
    }

    /** @return list<array{value: string, label: string, disabled?: bool}> */
    public function getOptions(Context $context): array
    {
        return $this->searchesServer() ? [] : $this->normalizeOptions($this->evaluate($this->options, $context));
    }

    /**
     * @param  array<string, string>  $labels
     */
    public function getOptionLabel(Context $context, string $value, array $labels = []): ?string
    {
        $context = clone $context;
        $context->state = clone $context->state;

        return $this->searchesServer() ? $this->evaluate($this->optionLabelUsing, $context, ['value' => $value]) : ($labels[$value] ?? null);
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

            return $this->normalizeOptions($this->evaluate($this->searchUsing, $context, ['search' => $arguments['search']]));
        })];
    }

    public function getProps(Context $context): array
    {
        $options = $this->getOptions($context);
        $labels = $this->getEnabledLabels($options);
        $value = $context->get($this->getName());
        $values = is_array($value) && array_is_list($value) ? array_filter($value, is_string(...)) : (is_string($value) && $value !== '' ? [$value] : []);
        $optionLabels = [];

        foreach (array_slice(array_values(array_unique($values)), 0, static::MAX_LABELS) as $value) {
            $label = $this->getOptionLabel($context, $value, $labels);
            if ($label !== null) {
                $optionLabels[$value] = $label;
            }
        }

        if (! $this->searchesServer() && $this->options instanceof Expression) {
            $context->prop('options', $this->options, $this);
        }

        return [
            ...parent::getProps($context),
            'placeholder' => $this->evaluateText($this->placeholder, $context, 'placeholder'),
            'multiple' => $this->evaluateBoolean($this->isMultiple, $context, 'multiple'),
            'searchable' => $this->searchesServer() || $this->evaluateBoolean($this->isSearchable, $context, 'searchable'),
            'searchesServer' => $this->searchesServer(),
            'options' => $options,
            'optionLabels' => (object) $optionLabels,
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

<?php

namespace Filament\Infolists\Concerns;

use ArrayAccess;
use Closure;
use Filament\Concerns\HasAttributeCase;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Schemas\Concerns\HasHint;
use Filament\Schemas\Concerns\HasName;
use Filament\Schemas\Slot;
use Illuminate\Support\Arr;
use LogicException;

trait HasEntryName
{
    use HasAttributeCase;
    use HasHint;
    use HasName;

    protected string $defaultLabel;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $label = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $placeholder = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $helperText = null;

    /** @var list<array<string, scalar | null> | Closure(mixed ...): array<string, scalar | null>> */
    protected array $extraEntryWrapperAttributes = [];

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isLabelHidden = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $isLabelInline = null;

    public function __construct(
        protected string $name,
    ) {
        if (preg_match('/(?:\A|\.)[\p{Z}\x{0009}-\x{000D}\x{0085}]*(?:\.|\z)/u', $name) !== 0) {
            throw new LogicException('Entry names must not contain blank segments.');
        }

        $this->defaultLabel = static::generateDefaultLabel($name);

        if (static::isBlank($this->defaultLabel)) {
            throw new LogicException('An entry name must generate a nonblank label.');
        }
    }

    public static function fromAttribute(HasAttribute $case): static
    {
        $attribute = $case->getAttribute();
        $entry = static::make($attribute->getName());
        $entry->attributeCase = $case;

        if (($label = $attribute->getLabel()) !== null) {
            $entry->label($label);
        }

        return $entry;
    }

    public function getKey(): ?string
    {
        // A plain preview can share a name with its field without claiming the field's key.
        return parent::getKey() ?? ($this->needsKey() ? $this->getName() : null);
    }

    public function isHidden(Context $context): bool
    {
        return parent::isHidden($context) || $this->getAttributeViewResponse($context)->denied();
    }

    protected function getEntryPath(Context $context): string
    {
        $prefix = $context->getEntryScope()['path'] ?? '';

        return $prefix === '' ? $this->getName() : $prefix . '.' . $this->getName();
    }

    protected function getSubjectState(Context $context): mixed
    {
        $state = $context->getSubjectScope()?->getDisplaySubject()?->read([$this->getEntryPath($context)]) ?? $context->getSubject();

        // Native array keys distinguish canonical list indices from literal map keys such as `01`.
        foreach (explode('.', $this->getEntryPath($context)) as $segment) {
            $state = (is_array($state) || $state instanceof ArrayAccess) && Arr::exists($state, $segment)
                ? $state[$segment]
                : ($state->{$segment} ?? null);
        }

        return $state;
    }

    /** @param string | Expression<string | null> | Closure | null $label */
    public function label(string | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $placeholder */
    public function placeholder(string | Expression | Closure | null $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $text */
    public function helperText(string | Expression | Closure | null $text): static
    {
        $this->helperText = $text;

        return $this;
    }

    /** @param array<string, scalar | null> | Closure $attributes */
    public function extraEntryWrapperAttributes(array | Closure $attributes, bool $merge = false): static
    {
        if (! $merge) {
            $this->extraEntryWrapperAttributes = [];
        }

        $this->extraEntryWrapperAttributes[] = $attributes;

        return $this;
    }

    /** @return array<string, string | true> */
    public function getExtraEntryWrapperAttributes(Context $context): array
    {
        return $this->evaluateAttributes($this->extraEntryWrapperAttributes, $context);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function hiddenLabel(bool | Expression | Closure $condition = true): static
    {
        $this->isLabelHidden = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure | null $condition */
    public function inlineLabel(bool | Expression | Closure | null $condition = true): static
    {
        $this->isLabelInline = $condition;

        return $this;
    }

    protected static function isBlank(string $value): bool
    {
        return ! preg_match('/[^\p{Z}\x{0009}-\x{000D}\x{0085}]/u', $value);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{label: string, hiddenLabel: bool, inlineLabel: bool}
     *
     * @internal
     */
    public function getEntryLabelProps(Context $context, array $parameters = ['state' => null]): array
    {
        $label = $this->label instanceof Expression ? $this->label->orIfBlank($this->defaultLabel) : $this->label;
        $label = $context->prop('label', $label, $this, $parameters);

        return [
            'label' => is_string($label) && ! static::isBlank($label) ? $label : $this->defaultLabel,
            'hiddenLabel' => $this->evaluateBoolean($this->isLabelHidden, $context, 'hiddenLabel', $parameters),
            'inlineLabel' => $this->evaluateBoolean($this->isLabelInline ?? $context->getEntryScope()['inlineLabel'] ?? false, $context, 'inlineLabel', $parameters),
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $valueProps
     * @return array<string, mixed>
     */
    protected function getEntryProps(Context $context, array $parameters, array $valueProps = []): array
    {
        $label = $this->getEntryLabelProps($context, $parameters);
        $props = [
            'label' => $label['label'],
            ...$valueProps,
            'placeholder' => $this->evaluateText($this->placeholder, $context, 'placeholder', $parameters),
            'hiddenLabel' => $label['hiddenLabel'],
            'inlineLabel' => $label['inlineLabel'],
        ];

        if ($this->helperText !== null) {
            $props['helperText'] = $this->evaluateText($this->helperText, $context, 'helperText', $parameters);
        }

        if (($attributes = $this->getExtraEntryWrapperAttributes($context)) !== []) {
            $props['extraEntryWrapperAttributes'] = $attributes;
        }

        return [...$props, ...$this->getHintProps($context, $parameters)];
    }

    /** @return list<Slot> */
    public function getSlots(): array
    {
        return [...parent::getSlots(), ...(($slot = $this->getHintActionsSlot()) === null ? [] : [$slot])];
    }

    /**
     * @param  string | Expression<string | null> | Closure(mixed ...): (string | null) | null  $setting
     * @param  array<string, mixed>  $parameters
     */
    protected function evaluateText(string | Expression | Closure | null $setting, Context $context, string $name, array $parameters = []): ?string
    {
        $text = $context->prop($name, $setting, $this, $parameters);

        return $text === '' ? null : $text;
    }
}

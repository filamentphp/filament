<?php

namespace Filament\Forms;

use JsonSerializable;

class SelectOption implements JsonSerializable
{
    protected bool $isDisabled = false;

    /** @var list<SelectOption> | null */
    protected ?array $options = null;

    public function __construct(protected string $value, protected string $label) {}

    public static function make(string $value, string $label): static
    {
        return app(static::class, ['value' => $value, 'label' => $label]);
    }

    /**
     * A group of options under a label.
     *
     * @param  array<array-key, string | SelectOption>  $options
     */
    public static function group(string $label, array $options): static
    {
        $group = app(static::class, ['value' => '', 'label' => $label]);
        $group->options = array_map(
            static fn (string | SelectOption $option, int | string $value): SelectOption => is_string($option) ? static::make((string) $value, $option) : $option,
            $options,
            array_keys($options),
        );

        return $group;
    }

    public function disabled(bool $condition = true): static
    {
        $this->isDisabled = $condition;

        return $this;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function isDisabled(): bool
    {
        return $this->isDisabled;
    }

    /** @return list<SelectOption> | null */
    public function getOptions(): ?array
    {
        return $this->options;
    }

    /** @return array{value: string, label: string, disabled?: true} | array{label: string, options: list<SelectOption>} */
    public function jsonSerialize(): array
    {
        if ($this->options !== null) {
            return ['label' => $this->getLabel(), 'options' => $this->options];
        }

        return ['value' => $this->getValue(), 'label' => $this->getLabel(), ...($this->isDisabled() ? ['disabled' => true] : [])];
    }
}

<?php

namespace Filament\Laravel\Forms;

use JsonSerializable;

class SelectOption implements JsonSerializable
{
    protected bool $isDisabled = false;

    public function __construct(protected string $value, protected string $label) {}

    public static function make(string $value, string $label): static
    {
        return app(static::class, ['value' => $value, 'label' => $label]);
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

    /** @return array{value: string, label: string, disabled?: true} */
    public function jsonSerialize(): array
    {
        return ['value' => $this->getValue(), 'label' => $this->getLabel(), ...($this->isDisabled() ? ['disabled' => true] : [])];
    }
}

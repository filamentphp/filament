<?php

namespace Filament\Forms;

use BackedEnum;
use JsonSerializable;

class SelectOption implements JsonSerializable
{
    protected bool $isDisabled = false;

    public function __construct(protected string | int | float | bool | BackedEnum $value, protected string $label) {}

    public static function make(string | int | float | bool | BackedEnum $value, string $label): static
    {
        return app(static::class, ['value' => $value, 'label' => $label]);
    }

    public function disabled(bool $condition = true): static
    {
        $this->isDisabled = $condition;

        return $this;
    }

    /** The value the form submits for the option. */
    public function getValue(): string | int | float | bool | BackedEnum
    {
        return $this->value;
    }

    /** The option's value as the browser holds it: text, such as `'true'` for `true`. */
    public function getBrowserValue(): string
    {
        return static::toText($this->value);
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
        return ['value' => $this->getBrowserValue(), 'label' => $this->getLabel(), ...($this->isDisabled() ? ['disabled' => true] : [])];
    }

    /** @internal */
    public static function toText(string | int | float | bool | BackedEnum $value): string
    {
        return match (true) {
            $value instanceof BackedEnum => (string) $value->value,
            is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        };
    }
}

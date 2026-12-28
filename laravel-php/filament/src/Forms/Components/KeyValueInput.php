<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Localization;
use Stringable;

/** @internal The value of a key-value row, which keeps the type of a value the user leaves alone. */
class KeyValueInput extends Field
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $placeholder = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isReadOnly = false;

    public function getType(): string
    {
        return 'key-value-input';
    }

    public function showsConflictValues(Context $context): bool
    {
        return true;
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return $this->hasFixedItemSettings();
    }

    /** @param string | Expression<string> | Closure | null $placeholder */
    public function placeholder(string | Expression | Closure | null $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function readOnly(bool | Expression | Closure $condition = true): static
    {
        $this->isReadOnly = $condition;

        return $this;
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return match (true) {
            // The browser would round these integers.
            is_int($value) && abs($value) > TextInput::MAX_SAFE_INTEGER, $value instanceof Stringable => (string) $value,
            default => $value,
        };
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return $value === '' ? null : $value;
    }

    protected function getTypeRules(Context $context): array
    {
        return [static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value !== null && ! is_scalar($value)) {
                $fail(Localization::get('filament-forms::validation.key_value.value'));
            }
        }];
    }

    public function getProps(Context $context): array
    {
        return [
            ...parent::getProps($context),
            'placeholder' => $this->evaluateText($this->placeholder, $context, 'placeholder'),
            'readOnly' => $this->evaluateBoolean($this->isReadOnly, $context, 'readOnly'),
        ];
    }
}

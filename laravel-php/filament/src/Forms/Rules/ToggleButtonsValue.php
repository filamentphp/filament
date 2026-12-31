<?php

namespace Filament\Forms\Rules;

use Closure;
use Filament\Context;
use Filament\Forms\Components\ToggleButtons;
use Illuminate\Contracts\Validation\ValidationRule;

class ToggleButtonsValue implements ValidationRule
{
    public bool $implicit = true;

    public function __construct(
        protected ToggleButtons $toggleButtons,
        protected Context $context,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $isMultiple = $this->toggleButtons->isMultiple($this->context);

        // `required` rejects an empty choice.
        if ($value === null || ($isMultiple && $value === [])) {
            return;
        }

        $values = $isMultiple ? $value : [$value];
        $enabled = array_fill_keys($this->toggleButtons->getInValidationRuleValues($this->context), true);
        $seen = [];

        $isValid = is_array($values) && array_is_list($values) && count($values) <= count($enabled);

        foreach ($isValid ? $values : [] as $item) {
            if (! is_string($item) || isset($seen[$item]) || ! isset($enabled[$item])) {
                $isValid = false;

                break;
            }

            $seen[$item] = true;
        }

        if ($isValid) {
            return;
        }

        $message = $this->toggleButtons->getValidationMessages($this->context)['in'] ?? null;
        $message === null ? $fail('validation.in')->translate() : $fail($message);
    }
}

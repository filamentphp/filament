<?php

namespace Filament\Forms\Rules;

use Closure;
use Filament\Context;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Contracts\Validation\ValidationRule;

class CheckboxListValue implements ValidationRule
{
    public bool $implicit = true;

    public function __construct(
        protected CheckboxList $checkboxList,
        protected Context $context,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === []) {
            $this->checkboxList->validateItemCount($this->context, 0, $fail);

            return;
        }

        if ($value === null) {
            return;
        }

        $invalid = function () use ($fail): void {
            $message = $this->checkboxList->getValidationMessages($this->context)['in'] ?? null;
            $message === null ? $fail('validation.in')->translate() : $fail($message);
        };

        if (! is_array($value) || ! array_is_list($value)) {
            $invalid();

            return;
        }

        $enabled = array_fill_keys($this->checkboxList->getInValidationRuleValues($this->context), true);

        // More values than enabled options can't all be distinct choices.
        if (count($value) > count($enabled)) {
            $invalid();

            return;
        }

        $seen = [];

        foreach ($value as $item) {
            if (! is_string($item) || isset($seen[$item])) {
                $invalid();

                return;
            }
            $seen[$item] = true;
        }

        if (! $this->checkboxList->validateItemCount($this->context, count($value), $fail)) {
            return;
        }

        foreach ($value as $item) {
            if (! isset($enabled[$item])) {
                $invalid();

                return;
            }
        }
    }
}

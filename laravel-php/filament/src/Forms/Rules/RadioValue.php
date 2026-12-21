<?php

namespace Filament\Forms\Rules;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Radio;
use Illuminate\Contracts\Validation\ValidationRule;

class RadioValue implements ValidationRule
{
    public bool $implicit = true;

    public function __construct(
        protected Radio $radio,
        protected Context $context,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || (is_string($value) && in_array($value, $this->radio->getInValidationRuleValues($this->context), strict: true))) {
            return;
        }

        $message = $this->radio->getValidationMessages($this->context)['in'] ?? null;
        $message === null ? $fail('validation.in')->translate() : $fail($message);
    }
}

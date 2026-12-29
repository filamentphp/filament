<?php

namespace Filament\Forms\Rules;

use Brick\Math\BigDecimal;
use Closure;
use Filament\Context;
use Filament\Forms\Components\TextInput;
use Filament\Localization;
use Illuminate\Contracts\Validation\ValidationRule;

/** Checks the value of a numeric or integer text input, which must be a JSON number, using Laravel's messages where they fit. */
class NumberValue implements ValidationRule
{
    public bool $implicit = true;

    public function __construct(
        protected TextInput $input,
        protected Context $context,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }

        $messages = $this->input->getValidationMessages($this->context);

        // A field's `validationMessages()` replace these by rule name, as they replace Laravel's own rules' messages.
        $reject = static function (string $rule, string $message, array $replacements = []) use ($fail, $messages): void {
            $placeholders = array_combine(array_map(static fn (string $name): string => ':' . $name, array_keys($replacements)), $replacements);

            match (true) {
                isset($messages[$rule]) => $fail(strtr($messages[$rule], $placeholders)),
                str_starts_with($message, 'validation.') => $fail($message)->translate($replacements),
                default => $fail(strtr($message, $placeholders)),
            };
        };

        if (! (is_int($value) || is_float($value)) || ! is_finite($value)) {
            $reject('numeric', 'validation.numeric');

            return;
        }

        $isInteger = $this->input->getInputType($this->context) === 'integer';

        if ($isInteger && is_float($value) && floor($value) !== $value) {
            $reject('integer', 'validation.integer');

            return;
        }

        if ($isInteger && abs($value) > TextInput::MAX_SAFE_INTEGER) {
            $reject('between', 'validation.between.numeric', ['min' => '-' . TextInput::MAX_SAFE_INTEGER, 'max' => (string) TextInput::MAX_SAFE_INTEGER]);

            return;
        }

        if (! $isInteger && static::significantDigits($value) > TextInput::MAX_SIGNIFICANT_DIGITS) {
            $reject('significant_digits', Localization::get('filament-forms::validation.significant_digits'), ['max' => (string) TextInput::MAX_SIGNIFICANT_DIGITS]);

            return;
        }

        $min = $this->input->getMinValue($this->context);

        if ($min !== null && $value < $min) {
            $reject('min', 'validation.min.numeric', ['min' => TextInput::formatNumber($min)]);

            return;
        }

        $max = $this->input->getMaxValue($this->context);

        if ($max !== null && $value > $max) {
            $reject('max', 'validation.max.numeric', ['max' => TextInput::formatNumber($max)]);

            return;
        }

        $step = $this->input->getStep($this->context);

        // Without `step()`, a numeric input takes any decimal and an integer input any integer.
        if ($step === null) {
            return;
        }

        // Compare decimal values, so the tolerance cannot grow to accept off-step numbers.
        if (BigDecimal::of(TextInput::formatNumber($value))
            ->minus(TextInput::formatNumber($min ?? 0))
            ->remainder(TextInput::formatNumber($step))
            ->isZero()) {
            return;
        }

        $replacements = ['value' => TextInput::formatNumber($step), 'min' => TextInput::formatNumber($min ?? 0)];

        if ($min === null || $min == 0) {
            $reject('multiple_of', 'validation.multiple_of', $replacements);
        } else {
            $reject('multiple_of', Localization::get('filament-forms::validation.multiple_of_with_min'), $replacements);
        }
    }

    /** How many significant digits `$number` has, written as the shortest text that reads back as it. */
    protected static function significantDigits(int | float $number): int
    {
        return max(strlen(trim(str_replace('.', '', TextInput::formatNumber($number)), '-0')), 1);
    }
}

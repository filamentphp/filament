<?php

namespace Filament\Forms\Rules;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Select;
use Illuminate\Contracts\Validation\ValidationRule;

class SelectValue implements ValidationRule
{
    public bool $implicit = true;

    public function __construct(protected Select $select, protected Context $context) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // The browser's value, before the select converts each to its option's value, such as `true` for `'true'`.
        $value = $this->select->toShape($this->context, $this->context->get($this->select->getName()));
        $multiple = $this->select->isMultiple($this->context);
        $invalid = static fn () => $fail('validation.in')->translate();

        if ($value === null || ($multiple && $value === [])) {
            return;
        }

        if ($multiple ? (! is_array($value) || ! array_is_list($value)) : ! is_string($value)) {
            $invalid();

            return;
        }

        $values = $multiple ? $value : [$value];
        $seen = [];

        foreach ($values as $item) {
            if (! is_string($item) || isset($seen[$item])) {
                $invalid();

                return;
            }
            $seen[$item] = true;
        }

        if ($this->select->searchesServer() && count($values) > Select::MAX_LABELS) {
            $fail('validation.max.array')->translate(['max' => Select::MAX_LABELS]);

            return;
        }

        $labels = $this->select->getEnabledLabels($this->select->rememberOptions($this->context, $values));

        foreach ($values as $item) {
            if (! array_key_exists($item, $labels)) {
                $invalid();

                return;
            }
        }
    }
}

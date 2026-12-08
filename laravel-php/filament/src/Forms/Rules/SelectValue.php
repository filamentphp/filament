<?php

namespace Filament\Laravel\Forms\Rules;

use Closure;
use Filament\Laravel\Context;
use Filament\Laravel\Forms\Select;
use Illuminate\Contracts\Validation\ValidationRule;

class SelectValue implements ValidationRule
{
    public bool $implicit = true;

    public function __construct(protected Select $select, protected Context $context) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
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

        $labels = $this->select->getEnabledLabels($this->select->getOptions($this->context));
        foreach ($values as $item) {
            if ($this->select->getOptionLabel($this->context, $item, $labels) === null) {
                $invalid();

                return;
            }
        }
    }
}

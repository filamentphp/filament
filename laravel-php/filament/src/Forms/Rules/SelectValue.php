<?php

namespace Filament\Forms\Rules;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Select;
use Illuminate\Contracts\Validation\ValidationRule;

class SelectValue implements ValidationRule
{
    public bool $implicit = true;

    public function __construct(
        protected Select $select,
        protected Context $context,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $multiple = $this->select->isMultiple($this->context);

        if ($multiple && $value === []) {
            $this->select->validateItemCount($this->context, 0, $fail);

            return;
        }

        if ($value === null) {
            return;
        }

        $invalid = function () use ($fail): void {
            $message = $this->select->getValidationMessages($this->context)['in'] ?? null;
            $message === null ? $fail('validation.in')->translate() : $fail($message);
        };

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

        // A trusted bound on resolver work, which neither `maxItems()` nor its messages change.
        if ($this->select->searchesServer() && count($values) > Select::MAX_LABELS) {
            $fail('validation.max.array')->translate(['max' => Select::MAX_LABELS]);

            return;
        }

        if ($multiple && ! $this->select->validateItemCount($this->context, count($values), $fail)) {
            return;
        }

        $labels = $this->select->getEnabledLabels($this->select->resolveOptions($this->context, $values));
        $cases = $this->select->getEnumValues($this->context);

        foreach ($values as $item) {
            if (! array_key_exists($item, $labels) || ($cases !== null && ! in_array($item, $cases, true))) {
                $invalid();

                return;
            }
        }
    }
}

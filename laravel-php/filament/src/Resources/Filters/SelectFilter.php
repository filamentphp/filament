<?php

namespace Filament\Resources\Filters;

class SelectFilter extends Filter
{
    /** @var array<int | string, string> */
    protected array $options = [];

    /** @param array<int | string, string> $options */
    public function options(array $options): static
    {
        $this->options = $options;

        return $this;
    }

    /** @return array<int | string, string> */
    public function getOptions(): array
    {
        return $this->options;
    }

    public function resolveValue(mixed $value): ?string
    {
        if ((! is_string($value) && ! is_int($value)) || ! array_key_exists($value, $this->getOptions())) {
            return null;
        }

        // PHP converts numeric string keys to integers. Compare codes like `10` and `010` as text.
        return (string) $value;
    }
}

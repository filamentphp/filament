<?php

namespace Filament\Resources\Filters;

use BackedEnum;
use Closure;
use Filament\Contracts\HasLabel;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Illuminate\Contracts\Support\Arrayable;
use LogicException;
use UnitEnum;

class SelectFilter extends Filter
{
    use EvaluatesResourceCallbacks;

    /** @var array<int | string, string> | Closure */
    protected array | Closure $options = [];

    /** @param array<int | string, string> | Arrayable<array-key, string> | class-string<UnitEnum> | Closure | null $options */
    public function options(array | Arrayable | string | Closure | null $options): static
    {
        $this->options = $options instanceof Closure ? $options : $this->normalizeOptions($options);

        return $this;
    }

    /** @return array<int | string, string> */
    public function getOptions(): array
    {
        return $this->options instanceof Closure ? $this->normalizeOptions($this->evaluate($this->options)) : $this->options;
    }

    /**
     * @return array{SelectFilter, SelectFilter}
     *
     * @internal
     */
    public function shareOptionsWith(SelectFilter $filter): array
    {
        $loader = $this->options;

        if ((! $loader instanceof Closure) || ($loader !== $filter->options)) {
            return [$this, $filter];
        }

        // A route can inherit a loader but still have its own comparison.
        $options = null;
        $load = function () use ($loader, &$options): array {
            return $options ??= $this->normalizeOptions($this->evaluate($loader));
        };
        $source = clone $this;
        $filter = clone $filter;
        $source->options = $filter->options = $load;

        return [$source, $filter];
    }

    /** @return array<int | string, string> */
    private function normalizeOptions(mixed $options): array
    {
        if ($options === null) {
            return [];
        }

        if (is_string($options) && enum_exists($options)) {
            $labels = [];

            foreach ($options::cases() as $case) {
                $labels[$case instanceof BackedEnum ? $case->value : $case->name] = ($case instanceof HasLabel ? $case->getLabel() : null) ?? $case->name;
            }

            return $labels;
        }

        if ($options instanceof Arrayable) {
            $options = $options->toArray();
        }

        if (! is_array($options)) {
            throw new LogicException('Select filter options must map values to labels.');
        }

        foreach ($options as $label) {
            if (! is_string($label)) {
                throw new LogicException('Select filter labels must be strings.');
            }
        }

        return $options;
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

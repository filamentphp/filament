<?php

namespace Filament\Resources\Filters;

use BackedEnum;
use Closure;
use Filament\Contracts\HasAttribute;
use Filament\EnumPresentation;
use Filament\Forms\SelectOption;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use ReflectionMethod;
use UnitEnum;

class SelectFilter extends TextFilter
{
    use EvaluatesResourceCallbacks;

    /** @var array<array-key, string | UnitEnum | SelectOption> | class-string<UnitEnum> | Closure | null */
    protected array | string | Closure | null $options = null;

    public static function fromAttribute(HasAttribute $case): static
    {
        $filter = parent::fromAttribute($case);
        $options = $case->getAttribute()->getOptions();

        // An options callback or expression takes form context, which filtering a list doesn't have.
        if (is_array($options)) {
            $choices = [];

            foreach ($options as $value => $option) {
                if ($option instanceof SelectOption) {
                    $key = $option->getValue();
                    $key = $key instanceof BackedEnum ? $key->value : $key;

                    // A filter can't group options or use other values as keys.
                    if (($option->getOptions() !== null) || ! (is_string($key) || is_int($key))) {
                        return $filter;
                    }

                    if (! $option->isDisabled()) {
                        $choices[$key] = $option;
                    }
                } elseif ($option instanceof UnitEnum) {
                    $choices[$option instanceof BackedEnum ? $option->value : $option->name] = $option;
                } elseif (is_string($option)) {
                    $choices[$value] = $option;
                } else {
                    return $filter;
                }
            }

            $filter->options = $choices;

            return $filter;
        }

        return is_string($options) ? $filter->options($options) : $filter;
    }

    /** @internal */
    public function forSelection(?Model $model, bool $resolveOptions): static
    {
        if ($resolveOptions && $this->options instanceof Closure) {
            $filter = clone $this;
            $filter->options = $this->resolveOptions();

            return $filter;
        }

        if ($model !== null && $this->options === null && is_string($options = $this->attributeCase?->getAttribute()->getOptions($model))) {
            return (clone $this)->options($options);
        }

        return $this;
    }

    /** @param array<int | string, string> | Arrayable<array-key, string> | class-string<UnitEnum> | Closure | null $options */
    public function options(array | Arrayable | string | Closure | null $options): static
    {
        $this->options = $options instanceof Closure ? $options : $this->normalizeOptions($options);

        return $this;
    }

    /** @return array<int | string, string> */
    public function getOptions(): array
    {
        $options = $this->resolveOptions();

        $labels = [];

        foreach (is_string($options) ? $options::cases() : $options as $value => $option) {
            if ($option instanceof UnitEnum) {
                $labels[$option instanceof BackedEnum ? $option->value : $option->name] = EnumPresentation::label($option);
            } else {
                $labels[$value] = $option instanceof SelectOption ? $option->getLabel() : $option;
            }
        }

        return $labels;
    }

    /**
     * @internal
     *
     * @return array<array-key, string | UnitEnum | SelectOption> | class-string<UnitEnum>
     */
    public function getFormOptions(): array | string
    {
        // A custom getter may restrict which options the user can see.
        if (new ReflectionMethod($this, 'getOptions')->getDeclaringClass()->name !== self::class) {
            return $this->getOptions();
        }

        return $this->resolveOptions();
    }

    /** @return array<array-key, string | UnitEnum | SelectOption> | class-string<UnitEnum> */
    private function resolveOptions(): array | string
    {
        return $this->options instanceof Closure ? $this->normalizeOptions($this->evaluate($this->options)) : ($this->options ?? []);
    }

    /**
     * @return array{SelectFilter, SelectFilter}
     *
     * @internal
     */
    public function shareOptionsWith(self $filter): array
    {
        $loader = $this->options;

        if ((! $loader instanceof Closure) || ($loader !== $filter->options)) {
            return [$this, $filter];
        }

        // A route can inherit a loader but still have its own comparison.
        $options = null;
        $load = function () use ($loader, &$options): array | string {
            return $options ??= $this->normalizeOptions($this->evaluate($loader));
        };
        $source = clone $this;
        $filter = clone $filter;
        $source->options = $filter->options = $load;

        return [$source, $filter];
    }

    /** @return array<int | string, string> | class-string<UnitEnum> */
    private function normalizeOptions(mixed $options): array | string
    {
        if ($options === null) {
            return [];
        }

        if (is_string($options) && enum_exists($options)) {
            return $options;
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

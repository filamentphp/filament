<?php

namespace Filament\Infolists\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Localization;
use LogicException;
use stdClass;
use Stringable;

/**
 * @phpstan-type Row array{key: string, value: string | int | float | bool | null}
 */
class KeyValueEntry extends Entry
{
    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $keyLabel = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $valueLabel = null;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->placeholder = static fn (): string => Localization::get('filament-infolists::components.entries.key_value.placeholder');
    }

    public function getType(): string
    {
        return 'key-value-entry';
    }

    /** @param string | Expression<string | null> | Closure | null $label */
    public function keyLabel(string | Expression | Closure | null $label): static
    {
        $this->keyLabel = $label;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $label */
    public function valueLabel(string | Expression | Closure | null $label): static
    {
        $this->valueLabel = $label;

        return $this;
    }

    /**
     * Accepts a key-to-value map or a list of `key` and `value` rows, returning the rows in order, or `null` when empty.
     *
     * @return list<Row> | null
     */
    protected function normalizeResolvedState(mixed $state, Context $context): ?array
    {
        if ($state === null) {
            return null;
        }

        $isMap = $state instanceof stdClass;

        if ($isMap) {
            $state = (array) $state;
        }

        if (! is_iterable($state)) {
            throw new LogicException('A key-value entry requires a map of keys to values or a list of rows.');
        }

        $state = is_array($state) ? $state : iterator_to_array($state);
        $rows = [];

        if ((! $isMap) && static::isListOfRows($state)) {
            foreach ($state as $row) {
                $rows[] = static::row(data_get($row, 'key'), data_get($row, 'value'));
            }
        } else {
            foreach ($state as $key => $value) {
                $rows[] = static::row($key, $value);
            }
        }

        return $rows === [] ? null : $rows;
    }

    /** @param array<array-key, mixed> $state */
    protected static function isListOfRows(array $state): bool
    {
        if (($state === []) || (! array_is_list($state))) {
            return false;
        }

        return array_all($state, static fn (mixed $item): bool => is_array($item) || is_object($item));
    }

    /** @return Row */
    protected static function row(mixed $key, mixed $value): array
    {
        if (! (is_string($key) || is_int($key))) {
            throw new LogicException('Each key-value row requires a string or integer key.');
        }

        return [
            'key' => (string) $key,
            'value' => match (true) {
                is_float($value) && (! is_finite($value)) => throw new LogicException('A key-value entry value must be a finite number.'),
                $value === null, is_scalar($value) => static::browserState($value),
                $value instanceof Stringable => (string) $value,
                default => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            },
        ];
    }

    protected function canDisplayStateInBrowser(): bool
    {
        return false;
    }

    protected function getValueProps(Context $context, mixed $state, array $parameters): array
    {
        return [
            ...parent::getValueProps($context, $state, $parameters),
            'keyLabel' => $this->evaluateLabel($this->keyLabel, Localization::get('filament-infolists::components.entries.key_value.columns.key.label'), $context, 'keyLabel', $parameters),
            'valueLabel' => $this->evaluateLabel($this->valueLabel, Localization::get('filament-infolists::components.entries.key_value.columns.value.label'), $context, 'valueLabel', $parameters),
            'rows' => $state ?? [],
        ];
    }

    /**
     * @param  string | Expression<string | null> | Closure | null  $label
     * @param  array<string, mixed>  $parameters
     */
    protected function evaluateLabel(string | Expression | Closure | null $label, string $default, Context $context, string $name, array $parameters): string
    {
        $label = $this->evaluateText($label instanceof Expression ? $label->orIfBlank($default) : $label, $context, $name, $parameters);

        return (($label === null) || static::isBlank($label)) ? $default : $label;
    }
}

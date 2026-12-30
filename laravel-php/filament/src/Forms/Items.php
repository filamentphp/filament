<?php

namespace Filament\Forms;

use Filament\Forms\Components\Field;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LogicException;
use stdClass;
use Traversable;

/** @internal */
class Items
{
    /**
     * @param  array<array-key, array<array-key, mixed>>  $items
     * @return array<array-key, array<array-key, mixed>>
     */
    public static function skeleton(array $items, ?string $identity, string $dataPath = ''): array
    {
        $empty = $dataPath === '' ? [] : Arr::undot([$dataPath => []]);

        return array_map(static fn (array $item): array => $identity === null ? $empty : [$identity => $item[$identity] ?? null] + $empty, $items);
    }

    public static function validKey(string $key): bool
    {
        return preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $key) === 1;
    }

    public static function isKeyList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && array_all($value, static fn (mixed $key): bool => is_string($key));
    }

    /**
     * Keys the items a callback set. A value that isn't made of items has the shape the field fills from.
     *
     * @return array<array-key, array<array-key, mixed>>
     */
    public static function normalize(FormState $state, string $path, Field $field): array
    {
        $value = $state->get($path);
        $written = $value instanceof Traversable ? iterator_to_array($value) : $value;
        $items = static::fromState(static::hasOnlyItems($written) ? $written : $field->getFilledItems($written));

        if ($value !== $items && $state->has($path)) {
            if ($state instanceof HookState) {
                $state->setNormalizedItems($path, $items);
            } else {
                $state->set($path, $items);
            }
        }

        return $items;
    }

    public static function hasOnlyItems(mixed $value): bool
    {
        if ((! is_array($value) && ! $value instanceof stdClass) || static::isKeyList($value)) {
            return true;
        }

        return array_all((array) $value, static fn (mixed $item): bool => $item instanceof stdClass || $item === [] || (is_array($item) && ! array_is_list($item)));
    }

    /** @return array<array-key, array<array-key, mixed>> */
    public static function fromState(mixed $value): array
    {
        return static::isKeyList($value)
            ? static::browser($value)
            : static::keyed($value);
    }

    /** @return array<array-key, array<array-key, mixed>> */
    public static function keyed(mixed $value, string $dataPath = ''): array
    {
        $value = $value instanceof stdClass ? (array) $value : $value;

        if (! is_array($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $key => $item) {
            if (! static::validKey((string) $key)) {
                $key = 0;

                while (array_key_exists($key, $items) || array_key_exists($key, $value)) {
                    $key++;
                }
            }
            $item = $item instanceof stdClass ? (array) $item : (is_array($item) ? $item : []);

            if ($dataPath !== '' && Arr::has($item, $dataPath)) {
                $data = Arr::get($item, $dataPath);

                if ($data instanceof stdClass) {
                    Arr::set($item, $dataPath, (array) $data);
                } elseif (! is_array($data) || ($data !== [] && array_is_list($data))) {
                    throw new LogicException("The item data at [{$key}.{$dataPath}] must be an object.");
                }
            }

            $items[$key] = $item;
        }

        return $items;
    }

    /** @return array<array-key, array<array-key, mixed>> */
    public static function browser(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $key) {
            if (is_string($key) && static::validKey($key)) {
                $items[$key] = [];
            }
        }

        return $items;
    }

    /** @param array<array-key, mixed> $items */
    public static function newKey(array $items): string
    {
        do {
            $key = strtolower(Str::random(8));
        } while (array_key_exists($key, $items));

        return $key;
    }
}

<?php

namespace Filament\Forms;

use Illuminate\Support\Str;
use stdClass;

/** @internal */
class Items
{
    /**
     * @param  array<array-key, array<array-key, mixed>>  $items
     * @return array<array-key, array<string, mixed>>
     */
    public static function skeleton(array $items, ?string $identity): array
    {
        return array_map(static fn (array $item): array => $identity === null ? [] : [$identity => $item[$identity] ?? null], $items);
    }

    public static function validKey(string $key): bool
    {
        return preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $key) === 1;
    }

    public static function isKeyList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && array_all($value, static fn (mixed $key): bool => is_string($key));
    }

    /** @return array<array-key, array<array-key, mixed>> */
    public static function normalize(FormState $state, string $path): array
    {
        $value = $state->get($path);
        $items = static::fromState($value);

        if ($value !== $items && $state->has($path)) {
            if ($state instanceof HookState) {
                $state->setNormalizedItems($path, $items);
            } else {
                $state->set($path, $items);
            }
        }

        return $items;
    }

    /** @return array<array-key, array<array-key, mixed>> */
    public static function fromState(mixed $value): array
    {
        return static::isKeyList($value)
            ? static::browser($value)
            : static::keyed($value);
    }

    /** @return array<array-key, array<array-key, mixed>> */
    public static function keyed(mixed $value): array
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
            $items[$key] = $item instanceof stdClass ? (array) $item : (is_array($item) ? $item : []);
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

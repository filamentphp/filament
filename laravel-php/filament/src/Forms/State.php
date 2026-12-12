<?php

namespace Filament\Forms;

use Illuminate\Support\Arr;

class State
{
    /** @var array<array-key, mixed> */
    private array $pendingKeys = [];

    /** @param array<array-key, mixed> $values */
    public function __construct(protected array $values = []) {}

    public function get(string $path): mixed
    {
        return Arr::get($this->values, $path);
    }

    public function has(string $path): bool
    {
        return Arr::has($this->values, $path);
    }

    public function set(string $path, mixed $value): void
    {
        // Only expand keys assigned directly by a hook. Numeric fields inside an item can also form a list of strings.
        if ($this->pendingKeys !== []) {
            $prefix = [];

            foreach (array_slice(explode('.', $path), 0, -1) as $segment) {
                $prefix[] = $segment;
                $parent = implode('.', $prefix);

                if (Arr::get($this->pendingKeys, $parent) === true) {
                    Arr::set($this->values, $parent, Items::browser($this->get($parent)));
                    Arr::forget($this->pendingKeys, $parent);
                }
            }

            Arr::forget($this->pendingKeys, $path);
        }

        if ($value !== [] && Items::isKeyList($value)) {
            Arr::set($this->pendingKeys, $path, true);
        }
        Arr::set($this->values, $path, $value);
    }

    /** @return array<array-key, mixed> */
    public function all(): array
    {
        return $this->values;
    }

    public static function relative(string $container, string $path): string
    {
        if (str_starts_with($path, '/')) {
            return substr($path, 1);
        }

        while (str_starts_with($path, '../')) {
            $container = str_contains($container, '.') ? substr($container, 0, (int) strrpos($container, '.')) : '';
            $path = substr($path, 3);
        }

        return trim($container . '.' . $path, '.');
    }
}

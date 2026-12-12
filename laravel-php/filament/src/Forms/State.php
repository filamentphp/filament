<?php

namespace Filament\Forms;

use Illuminate\Support\Arr;

class State
{
    /** @var array<array-key, mixed> */
    private array $containers = [];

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
        if (is_array($value) && $this->get($path) === $value) {
            return;
        }

        $prefix = [];

        foreach (array_slice(explode('.', $path), 0, -1) as $segment) {
            $prefix[] = $segment;
            $parent = implode('.', $prefix);

            // Only an assigned list can hold repeater keys. Numeric field names can make a container look like one too.
            if (Arr::has($this->containers, $parent)) {
                continue;
            }

            Arr::set($this->containers, $parent, []);
            $current = $this->get($parent);

            if (is_array($current) && array_is_list($current) && $current !== [] && array_all($current, static fn (mixed $key): bool => is_string($key))) {
                Arr::set($this->values, $parent, Items::browser($current));
            }
        }

        Arr::forget($this->containers, $path);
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

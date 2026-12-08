<?php

namespace Filament\Laravel\Forms;

use Illuminate\Support\Arr;

class State
{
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

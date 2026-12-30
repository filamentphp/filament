<?php

namespace Filament\Forms;

use Illuminate\Support\Arr;
use stdClass;

class FormState
{
    /**
     * @internal
     *
     * @var array<string, bool>
     */
    public array $dynamicInitialPaths = [];

    /** @param array<array-key, mixed> $values */
    public function __construct(
        protected array $values = [],
    ) {}

    public function get(string $path): mixed
    {
        return Arr::get($this->values, $path);
    }

    public function has(string $path): bool
    {
        return Arr::has($this->values, $path);
    }

    /** @internal */
    public function isDynamicInitialPath(string $path): bool
    {
        // An explicit child fill takes precedence over the row that supplied its siblings.
        while (! isset($this->dynamicInitialPaths[$path])) {
            $separator = strrpos($path, '.');

            if ($separator === false) {
                return false;
            }

            $path = substr($path, 0, $separator);
        }

        return $this->dynamicInitialPaths[$path];
    }

    public function set(string $path, mixed $value): void
    {
        $prefix = [];

        // A scalar can only be a field inside an item, never the item itself.
        // Its immediate parent may look like a list of keys when fields have numeric names.
        $canBeItem = is_array($value) || $value instanceof stdClass;

        foreach (array_slice(explode('.', $path), 0, $canBeItem ? -1 : -2) as $segment) {
            $prefix[] = $segment;
            $parent = implode('.', $prefix);
            $current = $this->get($parent);

            if ($current !== [] && Items::isKeyList($current)) {
                Arr::set($this->values, $parent, Items::browser($current));
            }
        }

        Arr::set($this->values, $path, $value);
    }

    /** @return array<array-key, mixed> */
    public function all(): array
    {
        return $this->values;
    }

    /** @internal */
    public function replaceWith(self $state): void
    {
        $this->values = $state->all();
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

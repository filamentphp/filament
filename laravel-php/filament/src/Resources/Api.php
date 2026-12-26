<?php

namespace Filament\Resources;

use ArrayObject;
use Illuminate\JsonSchema\Types\Type;
use stdClass;

class Api
{
    use Concerns\NarrowsReads;

    /** @var array<string, string> */
    protected array $attributeSchemas = [];

    public static function make(): static
    {
        return app(static::class);
    }

    /**
     * @return array<string, array{path: string, list?: string}>
     *
     * @internal
     */
    public function getRoutes(): array
    {
        $routes = [];

        if ($this->hasDefaultList()) {
            $routes['index'] = ['path' => '/'];
        }

        if ($this->hasRecord()) {
            $routes['show'] = ['path' => '{key}'];
        }

        foreach ($this->getLists() as $name) {
            $routes["lists.{$name}"] = ['path' => "lists/{$name}", 'list' => $name];
        }

        return $routes;
    }

    public function attributeSchema(string $name, ?Type $schema): static
    {
        if ($schema === null) {
            unset($this->attributeSchemas[$name]);
        } else {
            // Enum values and defaults may contain mutable objects shared across operations.
            $this->attributeSchemas[$name] = json_encode($schema->toArray(), JSON_THROW_ON_ERROR);
        }

        return $this;
    }

    /** @return array<array-key, mixed> | null */
    public function getAttributeSchema(string $name): ?array
    {
        if (! isset($this->attributeSchemas[$name])) {
            return null;
        }

        return array_map(self::schemaValue(...), (array) json_decode($this->attributeSchemas[$name], flags: JSON_THROW_ON_ERROR));
    }

    private static function schemaValue(mixed $value): mixed
    {
        if ((! is_array($value)) && (! $value instanceof stdClass)) {
            return $value;
        }

        // Preserve JSON objects even when their keys look like a list, including `{}`.
        $items = array_map(self::schemaValue(...), (array) $value);

        return ($value instanceof stdClass) && array_is_list($items) ? new ArrayObject($items) : $items;
    }
}

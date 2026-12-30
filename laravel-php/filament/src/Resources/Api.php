<?php

namespace Filament\Resources;

use ArrayObject;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Contracts\HasAttribute;
use Illuminate\JsonSchema\Types\Type;
use stdClass;

class Api
{
    use Concerns\NarrowsReads;

    protected bool $hasCreate = false;

    protected bool $hasUpdate = false;

    protected bool $hasDelete = false;

    /** @var list<string> | null */
    protected ?array $createOnly = null;

    /** @var list<string> | null */
    protected ?array $updateOnly = null;

    /** @var array<string, string> */
    protected array $attributeSchemas = [];

    public static function make(): static
    {
        return app(static::class);
    }

    public function create(bool $condition = true): static
    {
        $this->hasCreate = $condition;

        return $this;
    }

    public function update(bool $condition = true): static
    {
        $this->hasUpdate = $condition;

        return $this;
    }

    public function delete(bool $condition = true): static
    {
        $this->hasDelete = $condition;

        return $this;
    }

    public function hasCreate(): bool
    {
        return $this->hasCreate;
    }

    public function hasUpdate(): bool
    {
        return $this->hasUpdate;
    }

    public function hasDelete(): bool
    {
        return $this->hasDelete;
    }

    /** @param list<string | HasAttribute> | null $attributes */
    public function createOnly(?array $attributes): static
    {
        $this->createOnly = $this->attributeNames($attributes);

        return $this;
    }

    /** @param list<string | HasAttribute> | null $attributes */
    public function updateOnly(?array $attributes): static
    {
        $this->updateOnly = $this->attributeNames($attributes);

        return $this;
    }

    /**
     * @param  list<string | HasAttribute> | null  $attributes
     * @return list<string> | null
     */
    private function attributeNames(?array $attributes): ?array
    {
        return $attributes === null ? null : array_map(static fn (string | HasAttribute $attribute): string => is_string($attribute) ? $attribute : (string) $attribute->value, $attributes);
    }

    /** @return list<string> | null */
    public function getCreateOnly(): ?array
    {
        return $this->createOnly;
    }

    /** @return list<string> | null */
    public function getUpdateOnly(): ?array
    {
        return $this->updateOnly;
    }

    /**
     * @return array<string, array{method: string, path: string, action: class-string<CreateAction | EditAction | DeleteAction>}>
     *
     * @internal
     */
    public function getWriteRoutes(): array
    {
        return [
            ...($this->hasCreate() ? ['create' => ['method' => 'POST', 'path' => '/', 'action' => CreateAction::class]] : []),
            ...($this->hasUpdate() ? ['update' => ['method' => 'PATCH', 'path' => '{key}', 'action' => EditAction::class]] : []),
            ...($this->hasDelete() ? ['delete' => ['method' => 'DELETE', 'path' => '{key}', 'action' => DeleteAction::class]] : []),
        ];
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

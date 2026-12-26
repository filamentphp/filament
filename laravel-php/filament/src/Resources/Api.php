<?php

namespace Filament\Resources;

use ArrayObject;
use Closure;
use Illuminate\JsonSchema\Types\Type;
use stdClass;

class Api
{
    protected bool $isEnabled = true;

    protected bool $hasRecord = true;

    protected bool $hasDefaultList = true;

    protected ?Closure $modifyDefaultListUsing = null;

    /** @var array<string, Closure> */
    protected array $listModifiers = [];

    /** @var list<string> | null */
    protected ?array $recordOnly = null;

    /** @var list<string> */
    protected array $lists = [];

    /** @var list<string> | null */
    protected ?array $only = null;

    /** @var array<string, string> */
    protected array $attributeSchemas = [];

    public static function make(): static
    {
        return app(static::class);
    }

    public function enabled(bool $condition = true): static
    {
        $this->isEnabled = $condition;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->isEnabled;
    }

    public function record(bool $condition = true): static
    {
        $this->hasRecord = $condition;

        return $this;
    }

    public function hasRecord(): bool
    {
        return $this->hasRecord;
    }

    /** @param list<string> | null $attributes */
    public function recordOnly(?array $attributes): static
    {
        $this->recordOnly = $attributes;

        return $this;
    }

    /** @return list<string> | null */
    public function getRecordOnly(): ?array
    {
        $only = $this->getOnly();

        return (($only === null) || ($this->recordOnly === null))
            ? $this->recordOnly ?? $only
            : array_values(array_intersect($only, $this->recordOnly));
    }

    public function defaultList(bool | Closure $condition = true): static
    {
        $this->hasDefaultList = $condition !== false;
        $this->modifyDefaultListUsing = $condition instanceof Closure ? $condition : null;

        return $this;
    }

    public function hasDefaultList(): bool
    {
        return $this->hasDefaultList;
    }

    /** @param list<string> $lists */
    public function lists(array $lists): static
    {
        $this->lists = $lists;

        return $this;
    }

    /** @return list<string> */
    public function getLists(): array
    {
        return $this->lists;
    }

    public function modifyListUsing(string $name, ?Closure $callback): static
    {
        if ($callback === null) {
            unset($this->listModifiers[$name]);
        } else {
            $this->listModifiers[$name] = $callback;
        }

        return $this;
    }

    /** @internal */
    public function hasListModifier(?string $name): bool
    {
        return ($name === null ? $this->modifyDefaultListUsing : ($this->listModifiers[$name] ?? null)) !== null;
    }

    /** @internal */
    public function applyToList(RecordList $list, ?string $name): RecordList
    {
        $modify = $name === null ? $this->modifyDefaultListUsing : ($this->listModifiers[$name] ?? null);

        return $modify === null ? $list : $list->forApi($modify);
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

    /** @param list<string> | null $attributes */
    public function only(?array $attributes): static
    {
        $this->only = $attributes;

        return $this;
    }

    /** @return list<string> | null */
    public function getOnly(): ?array
    {
        return $this->only;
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

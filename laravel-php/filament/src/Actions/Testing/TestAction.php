<?php

namespace Filament\Actions\Testing;

use Closure;
use Filament\Actions\Action;
use Filament\Resources\Record;
use Illuminate\Database\Eloquent\Model;

class TestAction
{
    /** @var array<string, mixed>|(Closure(array<string, mixed>): bool)|null */
    protected array | Closure | null $arguments = null;

    protected string | bool | null $schemaComponent = null;

    protected ?string $schema = null;

    protected Model | Record | int | string | bool | null $table = null;

    protected bool $isBulk = false;

    public function __construct(
        protected string $name,
    ) {}

    public static function make(string $name): static
    {
        return app(static::class, ['name' => $name]);
    }

    /** @param array<string, mixed>|(Closure(array<string, mixed>): bool)|null $arguments */
    public function arguments(array | Closure | null $arguments): static
    {
        $this->arguments = $arguments;

        return $this;
    }

    public function schemaComponent(string | bool | null $component = true, ?string $schema = null): static
    {
        $this->schemaComponent = $component;
        $this->schema = $schema;

        return $this;
    }

    public function table(Model | Record | int | string | bool | null $record = true): static
    {
        $this->table = $record;

        return $this;
    }

    public function getTable(): Model | Record | int | string | bool | null
    {
        return $this->table;
    }

    public function bulk(bool $condition = true): static
    {
        $this->isBulk = $condition;

        return $this;
    }

    public function isBulk(): bool
    {
        return $this->isBulk;
    }

    public function getName(): string
    {
        $name = $this->name;

        if (is_subclass_of($name, Action::class) && is_callable([$name, 'getDefaultName'])) {
            $default = $name::getDefaultName();

            if (is_string($default)) {
                return $default;
            }
        }

        return $name;
    }

    public function getSchemaComponent(): string | bool | null
    {
        return $this->schemaComponent;
    }

    public function getSchema(): ?string
    {
        return $this->schema;
    }

    /** @return array<string, mixed>|null */
    public function getArguments(): ?array
    {
        return is_array($this->arguments) ? $this->arguments : null;
    }

    /** @param array<string, mixed> $actualArguments */
    public function checkArguments(array $actualArguments): bool
    {
        if ($this->arguments instanceof Closure) {
            return ($this->arguments)($actualArguments);
        }

        return array_all($this->arguments ?? [], static fn (mixed $value, string $key): bool => array_key_exists($key, $actualArguments) && $actualArguments[$key] === $value);
    }
}

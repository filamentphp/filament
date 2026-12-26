<?php

namespace Filament\History;

use Closure;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Illuminate\Database\Eloquent\Model;

class Tracking
{
    use EvaluatesResourceCallbacks;

    /** @var list<string> */
    protected array $fields = [];

    /** @var list<string> */
    protected array $withoutValues = [];

    protected ?Closure $condition = null;

    public static function make(): static
    {
        return app(static::class);
    }

    /** @param list<string> $fields */
    public function fields(array $fields): static
    {
        $this->fields = $fields;

        return $this;
    }

    /** @param list<string> $fields */
    public function withoutValues(array $fields): static
    {
        $this->withoutValues = $fields;

        return $this;
    }

    public function when(?Closure $condition): static
    {
        $this->condition = $condition;

        return $this;
    }

    /** @return list<string> */
    public function getFields(): array
    {
        return array_values(array_unique([...$this->fields, ...$this->withoutValues]));
    }

    /** @return list<string> */
    public function getFieldsWithoutValues(): array
    {
        return $this->withoutValues;
    }

    /** @internal */
    public function hasCondition(): bool
    {
        return $this->condition !== null;
    }

    public function shouldTrack(Model $record): bool
    {
        return $this->condition === null || $this->evaluate($this->condition, ['record' => $record]) === true;
    }
}

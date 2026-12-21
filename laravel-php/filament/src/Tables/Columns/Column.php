<?php

namespace Filament\Tables\Columns;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Resources\Attribute;
use Filament\Resources\Record;
use Illuminate\Support\Str;
use LogicException;

abstract class Column
{
    protected Attribute $attribute;

    protected bool $hasSortable = false;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $label = null;

    protected bool $hasState = false;

    protected mixed $state = null;

    protected ?Closure $formatStateUsing = null;

    public function __construct(
        protected string $name,
    ) {
        $this->attribute = Attribute::make($name);
    }

    public static function make(string $name): static
    {
        return app(static::class, ['name' => $name]);
    }

    public function __clone(): void
    {
        $this->attribute = clone $this->attribute;
    }

    abstract public function getType(): string;

    public function getName(): string
    {
        return $this->name;
    }

    /** @param string | Closure(mixed ...): (string | null) | null $label */
    public function label(string | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(Context $context): string
    {
        return $context->evaluate($this->label, parameters: ['column' => $this]) ?? Str::headline($this->getName());
    }

    public function sortable(bool | Closure $condition = true): static
    {
        $this->hasSortable = true;
        $this->attribute->sortable($condition);

        return $this;
    }

    public function getAttribute(): ?Attribute
    {
        return $this->hasState ? null : $this->attribute;
    }

    /** @internal */
    public function allowsSort(Attribute $attribute): bool
    {
        return ! $this->hasState && ((! $this->hasSortable) || ($attribute === $this->attribute) || $this->attribute->isSortable());
    }

    /** @param scalar | Closure | null $state */
    public function state(mixed $state): static
    {
        $this->hasState = true;
        $this->state = $state;

        return $this;
    }

    public function formatStateUsing(?Closure $callback): static
    {
        $this->formatStateUsing = $callback;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getProps(Context $context, mixed $state): array
    {
        return [];
    }

    /** @return array{type: string, props: array<string, mixed>} */
    public function render(Context $context, Record $record): array
    {
        $parameters = ['column' => $this, 'record' => $record];
        $state = $this->hasState ? $context->evaluate($this->state, parameters: $parameters) : ($record->attributes[$this->getName()] ?? null);

        if ($this->formatStateUsing !== null) {
            $state = $context->evaluate($this->formatStateUsing, parameters: [...$parameters, 'state' => $state]);
        }

        if ($state instanceof BackedEnum) {
            $state = $state->value;
        }

        if (($state !== null) && (! is_scalar($state))) {
            throw new LogicException('A table cell must be a scalar or null.');
        }

        $props = $this->getProps($context, $state);
        $props['state'] = is_int($state) && abs($state) > 9_007_199_254_740_991 ? (string) $state : $state;

        return ['type' => $this->getType(), 'props' => $props];
    }
}

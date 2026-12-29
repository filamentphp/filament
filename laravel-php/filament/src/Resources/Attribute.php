<?php

namespace Filament\Resources;

use Closure;
use Filament\Concerns\HasAttributeCase;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Tables\Columns\Column;
use Filament\Tables\Table;
use LogicException;

class Attribute
{
    use Concerns\CanBeRead;
    use HasAttributeCase;

    protected bool | Closure $isSortable = false;

    protected bool | Closure $isSearchable = false;

    public function __construct(
        protected string $name,
    ) {}

    public static function make(string $name): static
    {
        return app(static::class, ['name' => $name]);
    }

    public static function fromAttribute(HasAttribute $case): static
    {
        $attribute = $case->getAttribute();

        return static::make($attribute->getName())
            ->attributeCase($case)
            ->searchable(static fn (Context $context): bool => $attribute->isSearchable($context))
            ->sortable(static fn (Context $context): bool => $attribute->isSortable($context));
    }

    /**
     * @return list<static>
     *
     * @internal
     */
    public static function fromEnum(string $enum): array
    {
        if (! enum_exists($enum) || ! is_subclass_of($enum, HasAttribute::class)) {
            throw new LogicException("Resource attributes [{$enum}] must be an enum implementing `HasAttribute`.");
        }

        return array_map(static::fromAttribute(...), $enum::cases());
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @internal */
    public function attributeCase(?HasAttribute $case): static
    {
        $this->attributeCase = $case;

        return $this;
    }

    public function sortable(bool | Closure $condition = true): static
    {
        $this->isSortable = $condition;

        return $this;
    }

    public function isSortable(?Column $column = null, ?Table $table = null): bool
    {
        return $this->isSortable instanceof Closure
            ? $this->evaluate($this->isSortable, ['column' => $column, 'table' => $table]) === true
            : $this->isSortable;
    }

    public function searchable(bool | Closure $condition = true): static
    {
        $this->isSearchable = $condition;

        return $this;
    }

    public function isSearchable(): bool
    {
        return $this->isSearchable instanceof Closure
            ? $this->evaluate($this->isSearchable) === true
            : $this->isSearchable;
    }
}

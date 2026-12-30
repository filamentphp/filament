<?php

namespace Filament\Resources;

use Closure;
use Filament\Attribute as AttributeDefinition;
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

    protected bool | Closure | null $isSortable = null;

    protected bool | Closure | null $isSearchable = null;

    private ?AttributeDefinition $defaults = null;

    private ?self $source = null;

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

        $definition = static::make($attribute->getName())->attributeCase($case);
        $definition->defaults = $attribute;

        return $definition;
    }

    /** @internal */
    public function forSource(self $source): static
    {
        $attribute = (clone $this)->attributeCase($source->getAttributeCase());
        $attribute->source = $source;

        return $attribute;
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

    /** @internal */
    public function supportsSourceSort(): bool
    {
        $provider = $this->source ?? $this;

        return ($provider->isSortable ?? $provider->defaults?->getSortableCondition() ?? false) !== false;
    }

    public function isSortable(?Column $column = null, ?Table $table = null): bool
    {
        if ($this->source !== null && ! $this->source->isSortable($column, $table)) {
            return false;
        }

        return $this->isSortable instanceof Closure
            ? $this->evaluate($this->isSortable, ['column' => $column, 'table' => $table]) === true
            : ($this->isSortable ?? ($this->source !== null || $this->defaults?->isSortable(app(Context::class))));
    }

    public function searchable(bool | Closure $condition = true): static
    {
        $this->isSearchable = $condition;

        return $this;
    }

    public function isSearchable(): bool
    {
        if ($this->source !== null) {
            return $this->source->isSearchable() && $this->allowsListSearch();
        }

        return $this->isSearchable === null ? ($this->defaults?->isSearchable(app(Context::class)) ?? false) : $this->allowsListSearch();
    }

    /** @internal */
    public function isSourceSearchable(): bool
    {
        return ($this->source ?? $this)->isSearchable();
    }

    /** @internal */
    public function allowsListSearch(bool $inferred = false): bool
    {
        if ($inferred && $this->source === null) {
            // Without a provider case, the local rule already supplied the inferred capability.
            return true;
        }

        return $this->isSearchable instanceof Closure
            ? $this->evaluate($this->isSearchable) === true
            : ($this->isSearchable ?? true);
    }
}

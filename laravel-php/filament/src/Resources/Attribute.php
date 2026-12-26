<?php

namespace Filament\Resources;

use Closure;
use Filament\Concerns\HasAttributeCase;
use Filament\Contracts\HasAttribute;

class Attribute
{
    use Concerns\CanBeRead;
    use HasAttributeCase;

    protected bool | Closure $isSortable = false;

    public function __construct(
        protected string $name,
    ) {}

    public static function make(string $name): static
    {
        return app(static::class, ['name' => $name]);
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

    public function isSortable(): bool
    {
        return $this->isSortable instanceof Closure
            ? $this->evaluate($this->isSortable) === true
            : $this->isSortable;
    }
}

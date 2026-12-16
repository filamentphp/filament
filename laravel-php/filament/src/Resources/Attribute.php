<?php

namespace Filament\Resources;

use Closure;

class Attribute
{
    use Concerns\CanBeRead;

    protected bool | Closure $isSortable = false;

    public function __construct(protected string $name) {}

    public static function make(string $name): static
    {
        return app(static::class, ['name' => $name]);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function sortable(bool | Closure $condition = true): static
    {
        $this->isSortable = $condition;

        return $this;
    }

    public function isSortable(object $access): bool
    {
        return $this->isSortable instanceof Closure
            ? $this->evaluate($this->isSortable, ['access' => $access]) === true
            : $this->isSortable;
    }
}

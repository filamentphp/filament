<?php

namespace Filament\Schemas\Concerns;

use Illuminate\Support\Str;

trait HasName
{
    public static function make(string $name): static
    {
        return app(static::class, ['name' => $name]);
    }

    public function getName(): string
    {
        return $this->name;
    }

    protected static function generateDefaultLabel(string $name): string
    {
        return Str::ucfirst(str_replace(['-', '_'], ' ', Str::kebab(Str::afterLast($name, '.'))));
    }
}

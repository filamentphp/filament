<?php

namespace Filament\Resources;

class AttributeGroup
{
    use Concerns\CanBeRead;

    /** @var list<Attribute> */
    protected array $attributes = [];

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

    /** @param list<Attribute> $attributes */
    public function attributes(array $attributes): static
    {
        $this->attributes = $attributes;

        return $this;
    }

    /** @return list<Attribute> */
    public function getAttributes(): array
    {
        return $this->attributes;
    }
}

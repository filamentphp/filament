<?php

namespace Filament\Resources;

abstract class Read
{
    /** @var list<string> | null */
    protected ?array $only = null;

    public function __construct(protected ?string $name = null) {}

    public static function make(?string $name = null): static
    {
        return app(static::class, ['name' => $name]);
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    /** @param list<string> | null $attributes */
    public function only(?array $attributes): static
    {
        $this->only = $attributes;

        return $this;
    }

    /**
     * @param  list<string>  $attributes
     * @return list<string>
     *
     * @internal
     */
    public function selectAttributes(array $attributes): array
    {
        return $this->only === null ? $attributes : array_values(array_intersect($attributes, $this->only));
    }
}

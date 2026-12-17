<?php

namespace Filament\Resources;

class Api
{
    protected bool $isEnabled = true;

    protected bool $hasRecord = true;

    protected bool $hasDefaultList = true;

    /** @var list<string> */
    protected array $lists = [];

    /** @var list<string> | null */
    protected ?array $only = null;

    public static function make(): static
    {
        return app(static::class);
    }

    public function enabled(bool $condition = true): static
    {
        $this->isEnabled = $condition;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->isEnabled;
    }

    public function record(bool $condition = true): static
    {
        $this->hasRecord = $condition;

        return $this;
    }

    public function hasRecord(): bool
    {
        return $this->hasRecord;
    }

    public function defaultList(bool $condition = true): static
    {
        $this->hasDefaultList = $condition;

        return $this;
    }

    public function hasDefaultList(): bool
    {
        return $this->hasDefaultList;
    }

    /** @param list<string> $lists */
    public function lists(array $lists): static
    {
        $this->lists = $lists;

        return $this;
    }

    /** @return list<string> */
    public function getLists(): array
    {
        return $this->lists;
    }

    /** @param list<string> | null $attributes */
    public function only(?array $attributes): static
    {
        $this->only = $attributes;

        return $this;
    }

    /** @return list<string> | null */
    public function getOnly(): ?array
    {
        return $this->only;
    }
}

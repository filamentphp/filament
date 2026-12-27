<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Resources\RecordList;

trait NarrowsReads
{
    protected bool $isEnabled = true;

    protected bool $hasRecord = true;

    protected bool $hasDefaultList = true;

    protected ?Closure $modifyDefaultListUsing = null;

    /** @var array<string, Closure> */
    protected array $listModifiers = [];

    /** @var list<string> | null */
    protected ?array $recordOnly = null;

    /** @var list<string> */
    protected array $lists = [];

    /** @var list<string> | null */
    protected ?array $only = null;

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

    /** @param list<string> | null $attributes */
    public function recordOnly(?array $attributes): static
    {
        $this->recordOnly = $attributes;

        return $this;
    }

    /** @return list<string> | null */
    public function getRecordOnly(): ?array
    {
        $only = $this->getOnly();

        return (($only === null) || ($this->recordOnly === null))
            ? $this->recordOnly ?? $only
            : array_values(array_intersect($only, $this->recordOnly));
    }

    public function defaultList(bool | Closure $condition = true): static
    {
        $this->hasDefaultList = $condition !== false;
        $this->modifyDefaultListUsing = $condition instanceof Closure ? $condition : null;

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

    public function modifyListUsing(string $name, ?Closure $callback): static
    {
        if ($callback === null) {
            unset($this->listModifiers[$name]);
        } else {
            $this->listModifiers[$name] = $callback;
        }

        return $this;
    }

    /** @internal */
    public function hasListModifier(?string $name): bool
    {
        return ($name === null ? $this->modifyDefaultListUsing : ($this->listModifiers[$name] ?? null)) !== null;
    }

    /** @internal */
    public function applyToList(RecordList $list, ?string $name): RecordList
    {
        $modify = $name === null ? $this->modifyDefaultListUsing : ($this->listModifiers[$name] ?? null);

        return $modify === null ? $list : $list->narrowedBy($modify);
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

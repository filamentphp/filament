<?php

namespace Filament\Resources\Filters;

use Closure;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;

class Indicator
{
    use EvaluatesResourceCallbacks;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isRemovable = true;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $removeField = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $color = null;

    /** @param string | Closure(mixed ...): string $label */
    public function __construct(
        protected string | Closure $label,
    ) {}

    public static function make(string | Closure $label): static
    {
        return app(static::class, ['label' => $label]);
    }

    public function label(string | Closure $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function removable(bool | Closure $condition = true): static
    {
        $this->isRemovable = $condition;

        return $this;
    }

    public function removeField(string | Closure | null $name): static
    {
        $this->removeField = $name;

        return $this;
    }

    public function color(string | Closure | null $color): static
    {
        $this->color = $color;

        return $this;
    }

    public function getLabel(): string
    {
        return $this->label instanceof Closure ? $this->evaluate($this->label, ['indicator' => $this]) : $this->label;
    }

    public function isRemovable(): bool
    {
        return $this->isRemovable instanceof Closure ? $this->evaluate($this->isRemovable, ['indicator' => $this]) : $this->isRemovable;
    }

    public function getRemoveField(): ?string
    {
        return $this->removeField instanceof Closure ? $this->evaluate($this->removeField, ['indicator' => $this]) : $this->removeField;
    }

    public function getColor(): ?string
    {
        return $this->color instanceof Closure ? $this->evaluate($this->color, ['indicator' => $this]) : $this->color;
    }
}

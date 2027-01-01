<?php

namespace Filament\Tables\Columns\Concerns;

use Closure;
use Filament\Alignment;
use Filament\Context;
use Filament\Tables\Table;
use LogicException;

trait HasAlignment
{
    /** @var Alignment | string | Closure(mixed ...): (Alignment | string | null) | null */
    protected Alignment | string | Closure | null $alignment = null;

    /** Set by a shortcut such as `alignCenter()`: while it's false, the default alignment applies. */
    protected bool | Closure $alignmentCondition = true;

    /** @param Alignment | string | Closure(mixed ...): (Alignment | string | null) | null $alignment */
    public function alignment(Alignment | string | Closure | null $alignment): static
    {
        $this->alignment = $alignment;
        $this->alignmentCondition = true;

        return $this;
    }

    public function alignStart(bool | Closure $condition = true): static
    {
        return $this->align(Alignment::Start, $condition);
    }

    public function alignCenter(bool | Closure $condition = true): static
    {
        return $this->align(Alignment::Center, $condition);
    }

    public function alignEnd(bool | Closure $condition = true): static
    {
        return $this->align(Alignment::End, $condition);
    }

    public function alignJustify(bool | Closure $condition = true): static
    {
        return $this->align(Alignment::Justify, $condition);
    }

    public function alignBetween(bool | Closure $condition = true): static
    {
        return $this->align(Alignment::Between, $condition);
    }

    public function alignLeft(bool | Closure $condition = true): static
    {
        return $this->align(Alignment::Left, $condition);
    }

    public function alignRight(bool | Closure $condition = true): static
    {
        return $this->align(Alignment::Right, $condition);
    }

    private function align(Alignment $alignment, bool | Closure $condition): static
    {
        $this->alignment = $alignment;
        $this->alignmentCondition = $condition;

        return $this;
    }

    /**
     * The alignment to send, or `null` for the default start alignment.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function resolveAlignment(Context $context, Table $table, array $parameters): ?string
    {
        if (($this->alignment === null) || ! $context->evaluateBoolean($this->alignmentCondition, $table, parameters: $parameters)) {
            return null;
        }

        $alignment = $context->evaluate($this->alignment, $table, $parameters);
        $alignment = is_string($alignment)
            ? (Alignment::tryFrom($alignment) ?? throw new LogicException('A column alignment must be start, left, center, end, right, justify or between.'))
            : $alignment;

        return ($alignment === Alignment::Start) ? null : $alignment?->value;
    }
}

<?php

namespace Filament\Tables\Columns\Layout;

use Closure;
use Filament\Alignment;
use Filament\Context;
use Filament\Tables\Columns\Column;
use Filament\Tables\Table;

class Stack extends Component
{
    protected int | string | Closure | null $space = null;

    protected Alignment | string | Closure | null $alignment = null;

    protected bool | Closure $alignmentCondition = true;

    /** @param list<Column | Component> $schema */
    public static function make(array $schema): static
    {
        return app(static::class)->schema($schema);
    }

    public function space(int | string | Closure | null $space = 1): static
    {
        $this->space = $space;

        return $this;
    }

    public function alignment(Alignment | string | Closure | null $alignment): static
    {
        $this->alignment = $alignment;
        $this->alignmentCondition = true;

        return $this;
    }

    protected function align(Alignment $alignment, bool | Closure $condition): static
    {
        $this->alignment = $alignment;
        $this->alignmentCondition = $condition;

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

    public function alignLeft(bool | Closure $condition = true): static
    {
        return $this->align(Alignment::Left, $condition);
    }

    public function alignRight(bool | Closure $condition = true): static
    {
        return $this->align(Alignment::Right, $condition);
    }

    public function alignJustify(bool | Closure $condition = true): static
    {
        return $this->align(Alignment::Justify, $condition);
    }

    public function alignBetween(bool | Closure $condition = true): static
    {
        return $this->align(Alignment::Between, $condition);
    }

    protected function getProps(Context $context, Table $table, array $parameters): array
    {
        $space = $context->evaluate($this->space, $table, $parameters);
        $alignment = $context->evaluateBoolean($this->alignmentCondition, $table, parameters: $parameters)
            ? $context->evaluate($this->alignment, $table, $parameters)
            : null;

        return [
            'type' => 'stack',
            ...$space !== null ? ['space' => $space] : [],
            ...$alignment !== null ? ['alignment' => $alignment instanceof Alignment ? $alignment->value : $alignment] : [],
        ];
    }
}

<?php

namespace Filament\Tables\Columns\Concerns;

use Closure;
use Filament\Breakpoint;
use Filament\Context;
use Filament\Resources\Record;
use Filament\Schemas\Columns;
use Filament\Tables\Columns\Column;
use Filament\Tables\Table;

trait HasLayout
{
    protected bool | Closure $isHidden = false;

    protected bool | Closure $isVisible = true;

    /** @var Breakpoint | string | Closure(mixed ...): (Breakpoint | string | null) | null */
    protected Breakpoint | string | Closure | null $visibleFrom = null;

    /** @var Breakpoint | string | Closure(mixed ...): (Breakpoint | string | null) | null */
    protected Breakpoint | string | Closure | null $hiddenFrom = null;

    protected bool | Closure | null $canGrow = null;

    /** @var array<string, int | 'full'> */
    protected array $columnSpan = [];

    public function hidden(bool | Closure $condition = true): static
    {
        $this->isHidden = $condition;

        return $this;
    }

    public function visible(bool | Closure $condition = true): static
    {
        $this->isVisible = $condition;

        return $this;
    }

    public function visibleFrom(Breakpoint | string | Closure | null $breakpoint): static
    {
        $this->visibleFrom = $breakpoint;

        return $this;
    }

    public function hiddenFrom(Breakpoint | string | Closure | null $breakpoint): static
    {
        $this->hiddenFrom = $breakpoint;

        return $this;
    }

    public function grow(bool | Closure | null $condition = true): static
    {
        $this->canGrow = $condition;

        return $this;
    }

    /** @param array<string, int | 'full'> | int $span */
    public function columnSpan(array | int $span): static
    {
        $this->columnSpan = Columns::merge($this->columnSpan, $span, allowFull: true);

        return $this;
    }

    public function columnSpanFull(): static
    {
        return $this->columnSpan(['default' => 'full']);
    }

    /** @return array<string, mixed> */
    protected function layoutParameters(Table $table, ?Record $record, ?object $rowLoop): array
    {
        return ['table' => $table, 'record' => $record, 'rowLoop' => $rowLoop] + [($this instanceof Column ? 'column' : 'layout') => $this];
    }

    public function isHidden(Context $context, Table $table, ?Record $record = null, ?object $rowLoop = null, bool $staticOnly = false): bool
    {
        if ($staticOnly) {
            return ($this->isHidden === true) || ($this->isVisible === false);
        }

        if (($this->isHidden === false) && ($this->isVisible === true)) {
            return false;
        }

        $parameters = $this->layoutParameters($table, $record, $rowLoop);

        return $context->evaluateBoolean($this->isHidden, $table, parameters: $parameters)
            || ! $context->evaluateBoolean($this->isVisible, $table, parameters: $parameters);
    }

    protected function breakpoint(Breakpoint | string | null $value): ?string
    {
        return is_string($value) ? Breakpoint::from($value)->value : $value?->value;
    }

    public function hasDynamicBreakpoints(): bool
    {
        return ($this->visibleFrom instanceof Closure) || ($this->hiddenFrom instanceof Closure);
    }

    /** @return array<string, mixed> */
    public function getLayoutProps(Context $context, Table $table, ?Record $record = null, ?object $rowLoop = null): array
    {
        $parameters = $this->layoutParameters($table, $record, $rowLoop);

        return array_filter([
            'visibleFrom' => $this->breakpoint($context->evaluate($this->visibleFrom, $table, $parameters)),
            'hiddenFrom' => $this->breakpoint($context->evaluate($this->hiddenFrom, $table, $parameters)),
            'grow' => $record && $table->hasColumnsLayout() && ($context->evaluate($this->canGrow, $table, $parameters) === false) ? false : null,
            'columnSpan' => $record && $table->hasColumnsLayout() && $this->columnSpan ? $this->columnSpan : null,
        ], static fn ($value): bool => $value !== null);
    }
}

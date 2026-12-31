<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\GridDirection;
use Filament\Schemas\Columns;
use LogicException;

/** Arranges a field's options in responsive columns, filling down each column or across each row. */
trait HasGridDirection
{
    /** @var array<string, int> */
    protected array $optionColumns = [];

    /** @var GridDirection | string | Expression<GridDirection | string> | Closure | null */
    protected GridDirection | string | Expression | Closure | null $gridDirection = null;

    /** @param array<string, int | Closure | null> | int | Expression<mixed> | Closure | null $columns */
    public function columns(array | int | Expression | Closure | null $columns = 2): static
    {
        if (! is_array($columns) && ! is_int($columns)) {
            throw new LogicException('Option columns must be fixed counts.');
        }

        $this->optionColumns = Columns::merge($this->optionColumns, $columns);

        return $this;
    }

    /** @return array<string, int> */
    public function getColumns(): array
    {
        return $this->optionColumns;
    }

    /** @param GridDirection | string | Expression<GridDirection | string> | Closure | null $gridDirection */
    public function gridDirection(GridDirection | string | Expression | Closure | null $gridDirection): static
    {
        if ($gridDirection instanceof Expression) {
            $gridDirection = $gridDirection->mapResults(static fn (mixed $direction): string => is_string($direction) && GridDirection::tryFrom($direction) !== null
                ? $direction
                : throw new LogicException('Grid direction must be row or column.'));
        }

        $this->gridDirection = $gridDirection;

        return $this;
    }

    public function getGridDirection(Context $context): ?GridDirection
    {
        $direction = $context->prop('gridDirection', $this->gridDirection, $this);

        return $direction instanceof GridDirection ? $direction : (is_string($direction) ? GridDirection::tryFrom($direction) : null);
    }

    /** @return array{columns?: array<string, int>, gridDirection?: string} */
    protected function getOptionGridProps(Context $context): array
    {
        return [
            ...(($columns = $this->getColumns()) === [] ? [] : ['columns' => $columns]),
            ...(($direction = $this->getGridDirection($context)) === null ? [] : ['gridDirection' => $direction->value]),
        ];
    }
}

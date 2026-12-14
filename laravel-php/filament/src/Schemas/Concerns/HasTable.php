<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Context;
use Filament\Schemas\TableColumn;
use LogicException;

trait HasTable
{
    /** @var list<TableColumn> | Closure(mixed ...): (list<TableColumn> | null) | null */
    protected array | Closure | null $table = null;

    /** @param list<TableColumn> | Closure(mixed ...): (list<TableColumn> | null) | null $columns */
    public function table(array | Closure | null $columns): static
    {
        $this->table = $columns;

        return $this;
    }

    public function validateFixedSchema(): void
    {
        if (is_array($this->table) && $this->table !== []) {
            $this->validateTableColumns($this->table);
        }
    }

    protected function hasFixedTable(): bool
    {
        return ! $this->table instanceof Closure && array_all($this->table ?? [], static fn (TableColumn $column): bool => $column->supportsLocalItems());
    }

    /** @param array<array-key, mixed> $columns */
    protected function validateTableColumns(array $columns): void
    {
        if (! array_is_list($columns) || ! array_all($columns, static fn (mixed $column): bool => $column instanceof TableColumn)) {
            throw new LogicException('A table requires a list of TableColumn objects.');
        }

        if (! $this->hasDynamicSchema()) {
            $this->validateItemSchema(count($this->getSchema()->getComponents()), ['table' => $columns]);
        }
    }

    public function validateItemSchema(int $componentCount, array $props): void
    {
        if (is_array($props['table'] ?? null) && count($props['table']) !== $componentCount) {
            throw new LogicException('A table requires one column per component in the item schema.');
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return list<array<string, mixed>> | null
     */
    protected function getTableProps(Context $context, array $parameters = []): ?array
    {
        $columns = $this->table instanceof Closure ? $this->evaluate($this->table, $context->inside(''), $parameters) : $this->table;

        if ($columns === null || $columns === []) {
            return null;
        }

        $this->validateTableColumns($columns);

        return array_map(fn (TableColumn $column): array => $column->getProps($context, $this, $parameters), $columns);
    }
}

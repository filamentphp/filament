<?php

namespace Filament\Tables\Columns\Layout;

use Filament\Context;
use Filament\Schemas\Columns;
use Filament\Tables\Table;

class Grid extends Component
{
    /** @var array<string, int> */
    protected array $columns = [];

    /** @param array<string, ?int> | int | null $columns */
    public static function make(array | int | null $columns = 2): static
    {
        return app(static::class)->columns($columns);
    }

    /** @param array<string, ?int> | int | null $columns */
    public function columns(array | int | null $columns = 2): static
    {
        foreach (is_array($columns) ? $columns : ['lg' => $columns] as $breakpoint => $count) {
            if ($count === null) {
                unset($this->columns[$breakpoint]);
            } else {
                $this->columns = Columns::merge($this->columns, [$breakpoint => $count]);
            }
        }

        return $this;
    }

    protected function getProps(Context $context, Table $table, array $parameters): array
    {
        return ['type' => 'grid', ...$this->columns ? ['columns' => $this->columns] : []];
    }
}

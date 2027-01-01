<?php

namespace Filament\Tables\Columns;

use Closure;
use Filament\Context;
use Filament\Tables\Columns\Concerns\CanWrapHeader;
use Filament\Tables\Columns\Concerns\HasAlignment;
use Filament\Tables\Table;
use LogicException;

/** A heading shared by several adjacent columns. */
class ColumnGroup
{
    use CanWrapHeader;
    use HasAlignment;

    /** @var list<Column> */
    protected array $columns = [];

    /** @param list<Column> $columns */
    public function __construct(
        protected string | Closure $label,
        array $columns = [],
    ) {
        $this->columns($columns);
    }

    /** @param list<Column> $columns */
    public static function make(string | Closure $label, array $columns = []): static
    {
        return app(static::class, ['label' => $label, 'columns' => $columns]);
    }

    public function label(string | Closure $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** @param list<Column> $columns */
    public function columns(array $columns): static
    {
        $this->columns = $columns;

        return $this;
    }

    /** @return list<Column> */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /**
     * @internal
     *
     * @return array{label: string, alignment?: string, wrapHeader?: true}
     */
    public function getHeaderProps(Context $context, Table $table): array
    {
        $parameters = ['group' => $this, 'table' => $table, 'record' => null];
        $label = $context->evaluate($this->label, $table, $parameters);

        if (! is_string($label)) {
            throw new LogicException('A column group label must be a string.');
        }

        $alignment = $this->resolveAlignment($context, $table, $parameters);

        return [
            'label' => $label,
            ...$alignment !== null ? ['alignment' => $alignment] : [],
            ...$this->canHeaderWrap($context, $table, $parameters) ? ['wrapHeader' => true] : [],
        ];
    }
}

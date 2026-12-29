<?php

namespace Filament\Tables\Columns\Layout;

use Closure;
use Filament\Breakpoint;
use Filament\Context;
use Filament\Tables\Columns\Column;
use Filament\Tables\Table;

class Split extends Component
{
    /** @var Breakpoint | string | Closure(mixed ...): (Breakpoint | string | null) | null */
    protected Breakpoint | string | Closure | null $fromBreakpoint = null;

    /** @param list<Column | Component> $schema */
    public static function make(array $schema): static
    {
        return app(static::class)->schema($schema);
    }

    public function from(Breakpoint | string | Closure | null $breakpoint): static
    {
        $this->fromBreakpoint = $breakpoint;

        return $this;
    }

    protected function getProps(Context $context, Table $table, array $parameters): array
    {
        $from = $this->breakpoint($context->evaluate($this->fromBreakpoint, $table, $parameters));

        return ['type' => 'split', ...$from ? ['from' => $from] : []];
    }
}

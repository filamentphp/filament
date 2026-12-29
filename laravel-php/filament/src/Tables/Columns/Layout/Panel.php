<?php

namespace Filament\Tables\Columns\Layout;

use Filament\Context;
use Filament\Tables\Columns\Column;
use Filament\Tables\Table;

class Panel extends Component
{
    /** @param list<Column | Component> $schema */
    public static function make(array $schema): static
    {
        return app(static::class)->schema($schema);
    }

    protected function getProps(Context $context, Table $table, array $parameters): array
    {
        return ['type' => 'panel'];
    }
}

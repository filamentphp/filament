<?php

namespace Filament\Tables\Components;

use Filament\Schemas\Components\Component;

abstract class TableComponent extends Component
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    public static function make(): static
    {
        return app(static::class);
    }
}

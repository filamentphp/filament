<?php

namespace Filament\Tables\Components;

use Filament\Schemas\Components\Flex;

class Toolbar extends Flex
{
    public function getType(): string
    {
        return 'table-toolbar';
    }
}

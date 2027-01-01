<?php

declare(strict_types=1);

namespace Filament\Tables\Components;

class Pagination extends TableComponent
{
    public function getType(): string
    {
        return 'table-pagination';
    }
}

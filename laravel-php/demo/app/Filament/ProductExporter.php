<?php

namespace App\Filament;

use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;

class ProductExporter extends Exporter
{
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('name')->label('Product'),
            ExportColumn::fromAttribute(ProductAttribute::Price)->label('Price (£)')
                ->formatStateUsing(static fn (float $state): string => number_format($state, 2)),
            ExportColumn::fromAttribute(ProductAttribute::Stock),
        ];
    }
}

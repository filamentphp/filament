<?php

namespace App\Filament;

use App\Models\Product;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Illuminate\Database\Eloquent\Model;

class ProductImporter extends Importer
{
    protected static ?string $model = Product::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('name')->guesses(['Product'])->requiredMapping()->rules(['required', 'max:255'])->example('Desk lamp'),
            ImportColumn::fromAttribute(ProductAttribute::Price)->guesses(['Price (£)'])->requiredMapping()->numeric(decimalPlaces: 2)->rules(['required', 'numeric', 'min:0.01'])->example('29.95'),
            ImportColumn::fromAttribute(ProductAttribute::Stock)->requiredMapping()->integer()->rules(['required', 'integer', 'min:0'])->example(12),
        ];
    }

    public function resolveRecord(): Model
    {
        if ($this->data['name'] === null) {
            return new Product;
        }

        return $this->getQuery()->where('name', $this->data['name'])->first() ?? new Product;
    }
}

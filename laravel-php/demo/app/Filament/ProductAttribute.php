<?php

namespace App\Filament;

use Filament\Attribute;
use Filament\Contracts\HasAttribute;

enum ProductAttribute: string implements HasAttribute
{
    case Price = 'price';
    case Stock = 'stock';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Price => Attribute::make($this),
            self::Stock => Attribute::make($this)->label('In stock'),
        };
    }
}

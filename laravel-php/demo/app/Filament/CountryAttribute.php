<?php

namespace App\Filament;

use Filament\Attribute;
use Filament\Contracts\HasAttribute;

enum CountryAttribute: string implements HasAttribute
{
    case Name = 'name';
    case Region = 'region';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Name => Attribute::make($this)->sortable(),
            self::Region => Attribute::make($this),
        };
    }
}

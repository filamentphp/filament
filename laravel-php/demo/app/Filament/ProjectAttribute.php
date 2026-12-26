<?php

namespace App\Filament;

use Filament\Attribute;
use Filament\Contracts\HasAttribute;

enum ProjectAttribute: string implements HasAttribute
{
    case Name = 'name';
    case CreatedAt = 'created_at';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Name => Attribute::make($this)->label('Project')->sortable(),
            self::CreatedAt => Attribute::make($this)->label('Created')->sortable(),
        };
    }
}

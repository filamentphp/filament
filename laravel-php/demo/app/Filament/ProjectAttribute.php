<?php

namespace App\Filament;

use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Illuminate\Support\Facades\Lang;

enum ProjectAttribute: string implements HasAttribute
{
    case Name = 'name';
    case CreatedAt = 'created_at';
    case Labels = 'labels';
    case TagNames = 'tags.name';
    case TagTypes = 'tags.type';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Name => Attribute::make($this)->label('Project')->sortable(),
            self::CreatedAt => Attribute::make($this)->label('Created')->sortable(),
            self::TagNames, self::TagTypes => Attribute::make($this),
            self::Labels => Attribute::make($this)
                ->label(static fn (): string => Lang::string('Labels'))
                ->options(static fn (): array => [
                    'bug' => Lang::string('Bug'),
                    'feature' => Lang::string('Feature'),
                    'enhancement' => Lang::string('Enhancement'),
                    'documentation' => Lang::string('Documentation'),
                    'design' => Lang::string('Design'),
                    'testing' => Lang::string('Testing'),
                    'refactor' => Lang::string('Refactor'),
                    'urgent' => Lang::string('Urgent'),
                ]),
        };
    }
}

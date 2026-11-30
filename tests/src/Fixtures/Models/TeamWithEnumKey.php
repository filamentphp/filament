<?php

namespace Filament\Tests\Fixtures\Models;

use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;

class TeamWithEnumKey extends Team
{
    protected $table = 'teams';

    protected function casts(): array
    {
        return [
            'id' => IntegerBackedEnum::class,
        ];
    }
}

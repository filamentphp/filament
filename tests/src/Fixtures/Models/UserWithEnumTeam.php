<?php

namespace Filament\Tests\Fixtures\Models;

use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserWithEnumTeam extends User
{
    protected $table = 'users';

    protected function casts(): array
    {
        return [
            ...parent::casts(),
            'team_id' => IntegerBackedEnum::class,
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(TeamWithEnumKey::class, 'team_id');
    }
}

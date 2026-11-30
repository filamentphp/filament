<?php

namespace Filament\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserWithEnumKeyTeam extends User
{
    protected $table = 'users';

    public function team(): BelongsTo
    {
        return $this->belongsTo(TeamWithEnumKey::class, 'team_id');
    }
}

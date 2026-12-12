<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Builder;

class ActiveUser extends User
{
    protected $table = 'users';

    protected static function booted(): void
    {
        static::addGlobalScope('active', fn (Builder $query) => $query
            ->where('users.status', 'active')
            ->withCount(['posts' => fn (Builder $query) => $query->where('is_published', true)]));
    }
}

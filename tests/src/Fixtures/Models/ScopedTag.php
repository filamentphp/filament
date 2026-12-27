<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Builder;
use Spatie\Tags\Tag;

class ScopedTag extends Tag
{
    protected $table = 'tags';

    public function getForeignKey(): string
    {
        return 'tag_id';
    }

    protected static function booted(): void
    {
        static::addGlobalScope('visible', static fn (Builder $query) => $query->where(
            static fn (Builder $query) => $query->whereNot('type', 'hidden')->orWhereNull('type'),
        ));
    }
}

<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Tags\HasTags;

class ArticleWithScopedTags extends Model
{
    use HasTags;

    protected $table = 'articles';

    protected $guarded = [];

    public static function getTagClassName(): string
    {
        return ScopedTag::class;
    }
}

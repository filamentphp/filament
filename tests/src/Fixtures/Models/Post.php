<?php

namespace Filament\Tests\Fixtures\Models;

use Filament\Tests\Database\Factories\PostFactory;
use Filament\Tests\Fixtures\Enums\StringBackedEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\SoftDeletes;
use Znck\Eloquent\Relations\BelongsToThrough;
use Znck\Eloquent\Traits\BelongsToThrough as BelongsToThroughTrait;

class Post extends Model
{
    use BelongsToThroughTrait;
    use HasFactory;
    use SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'author_id' => 'integer',
            'rating' => 'integer',
            'sort' => 'integer',
            'string_backed_enum' => StringBackedEnum::class,
            'is_published' => 'boolean',
            'tags' => 'array',
            'json' => 'array',
            'json_array_of_objects' => 'array',
            'config' => 'array',
        ];
    }

    protected $guarded = [];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function activeAuthor(): BelongsTo
    {
        return $this->belongsTo(ActiveUser::class, 'author_id');
    }

    public function activeAuthorByScore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rating', 'score')->where('users.status', 'active');
    }

    public function authorBySort(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sort', 'score');
    }

    public function team(): BelongsToThrough
    {
        return $this->belongsToThrough(
            Team::class,
            User::class,
            foreignKeyLookup: [User::class => 'author_id'],
        );
    }

    public function teamThroughAuthor(): HasOneThrough
    {
        return $this->hasOneThrough(Team::class, User::class, 'id', 'id', 'author_id', 'team_id');
    }

    public function metadata(): HasOne
    {
        return $this->hasOne(PostMetadata::class);
    }

    public function config(string $key): mixed
    {
        return $this->config[$key] ?? null;
    }

    protected static function newFactory()
    {
        return PostFactory::new();
    }
}

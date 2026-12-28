<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $user_id
 * @property string | null $body
 */
class Post extends Model
{
    /** @return HasMany<PostNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(PostNote::class);
    }
}

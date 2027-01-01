<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $price
 * @property int $stock
 * @property ?Carbon $published_at
 * @property ?bool $is_featured
 */
class Product extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['published_at' => 'date', 'is_featured' => 'boolean'];
    }
}

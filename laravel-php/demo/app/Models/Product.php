<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $price
 * @property int $stock
 * @property ?Carbon $published_at
 */
class Product extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['published_at' => 'date'];
    }
}

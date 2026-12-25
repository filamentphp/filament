<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property string $price
 * @property int $stock
 */
class Product extends Model
{
    protected $guarded = [];
}

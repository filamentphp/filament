<?php

namespace Acme\Billing\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $customer
 * @property int $amount The amount in minor units, such as pence.
 * @property string $currency
 */
class Invoice extends Model
{
    protected $fillable = ['customer', 'amount', 'currency'];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }
}

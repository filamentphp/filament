<?php

namespace App\Policies;

use App\Models\User;

class ProductPolicy
{
    public function update(User $user): bool
    {
        return $user->manages_prices;
    }
}

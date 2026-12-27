<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class CorrectProduct
{
    /** @param array{price: string, stock: int} $data */
    public function __invoke(Product $product, array $data, User $user): void
    {
        Gate::forUser($user)->authorize('update', $product);

        $product->price = $data['price'];
        $product->stock = $data['stock'];
        $product->saveOrFail();
    }
}

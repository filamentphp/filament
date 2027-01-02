<?php

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

use function Filament\Testing\page;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    $this->seed();
    Storage::fake('local');

    $this->actingAs(User::where('email', 'admin@example.com')->sole());
});

function addProductImage(Product $product, string $name): Media
{
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

    return $product->addMediaFromString($png)->usingName($name)->usingFileName("{$name}.png")->toMediaCollection('product-images');
}

it('shows product images as signed thumbnails in the table, on the view page and in the edit form', function (): void {
    $lamp = Product::where('name', 'Oak desk lamp')->sole();
    $front = addProductImage($lamp, 'front');
    $back = addProductImage($lamp, 'back');

    $rows = collect(data_get(page($this, '/admin/products')->assertOk()->response->viewData('page'), 'props.page.schema.1.props.records'));
    $images = data_get($rows->firstWhere('cells.1.props.state', 'Oak desk lamp'), 'cells.0.props.items');

    expect($images)->toHaveCount(2)
        ->and($images[0]['src'])->toContain("{$front->id}/conversions/front-thumb.jpg")->toContain('expiration=');

    $view = data_get(page($this, "/admin/products/{$lamp->id}")->assertOk()->response->viewData('page'), 'props.page.schema.3.props.items.*.src');
    expect($view)->toHaveCount(2)
        ->and($view[0])->toContain("{$front->id}/front.png")
        ->and($view[1])->toContain("{$back->id}/back.png");

    page($this, "/admin/products/{$lamp->id}/edit")->assertOk()->assertSchemaStateSet(['images' => [['reference' => $front->uuid, 'name' => 'front'], ['reference' => $back->uuid, 'name' => 'back']]]);
});

<?php

namespace Filament\Tests\Schemas\Components\Concerns;

use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('filament:assets');
});

it('can partially render specified fields and the current component after state updates', function (): void {
    $this->actingAs(User::factory()->create());

    $productName = 'Summer linen shirt';

    $page = visit('/partial-rendering-browser-test');

    $productSku = $page->text('.product-sku');

    $page
        ->fill('#form\.product_name', $productName)
        ->assertValue('#form\.product_slug', Str::slug($productName))
        ->assertSeeIn('.product-sku', $productSku)
        ->assertNoSmoke();

    $postTitle = 'A guide to summer travel';
    $postReference = $page->text('.post-reference');

    $page
        ->fill('#form\.post_title', $postTitle)
        ->assertSee('/' . Str::slug($postTitle))
        ->assertSeeIn('.post-reference', $postReference)
        ->assertNoSmoke();
});

it('can partially render the children of a `Flex`', function (): void {
    $this->actingAs(User::factory()->create());

    $isGrowable = "document.querySelector('#form\\\\.event_slug').closest('.fi-sc-flex > *').classList.contains('fi-growable')";

    visit('/partial-rendering-browser-test')
        ->assertScript($isGrowable)
        ->assertDontSee('Event Venue')
        ->fill('#form\.event_name', 'Summer fair')
        ->assertSee('Slug of Summer fair')
        ->assertScript($isGrowable)
        ->assertSee('Event Venue')
        ->assertNoSmoke();
});

it('can poll the children of a `Flex`', function (): void {
    $this->actingAs(User::factory()->create());

    $page = visit('/partial-rendering-browser-test');

    $clock = $page->text('.event-clock');

    $page
        ->wait(2)
        ->assertDontSeeIn('.event-clock', $clock)
        ->assertNoSmoke();
});

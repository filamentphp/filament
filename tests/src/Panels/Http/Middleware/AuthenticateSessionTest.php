<?php

use Filament\Facades\Filament;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;

uses(TestCase::class);

it('does not store a `Referer` from another host as the intended URL when the session is no longer valid', function (): void {
    $this
        ->actingAs(User::factory()->create())
        ->withSession(['password_hash_' . Filament::getAuthGuard() => 'outdated'])
        ->withHeader('Referer', 'https://example.org/session-expired')
        ->post(Filament::getLogoutUrl())
        ->assertRedirect(Filament::getLoginUrl())
        ->assertSessionHas('url.intended', url('/'));

    $this->assertGuest();
});

it('stores a `Referer` from the app host as the intended URL when the session is no longer valid', function (): void {
    $this
        ->actingAs(User::factory()->create())
        ->withSession(['password_hash_' . Filament::getAuthGuard() => 'outdated'])
        ->withHeader('Referer', $referer = url('/posts?page=2'))
        ->post(Filament::getLogoutUrl())
        ->assertRedirect(Filament::getLoginUrl())
        ->assertSessionHas('url.intended', $referer);

    $this->assertGuest();
});

<?php

namespace Filament\Tests\Panels\Http\Middleware;

use Filament\Facades\Filament;
use Filament\Tests\TestCase;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

uses(TestCase::class);

it('does not store a `Referer` from another host as the intended URL of an unauthenticated request', function (string $referer): void {
    $this
        ->withHeader('Referer', $referer)
        ->post(Filament::getLogoutUrl())
        ->assertRedirect(Filament::getLoginUrl())
        ->assertSessionHas('url.intended', url('/'));
})->with([
    'another host' => 'https://example.org/session-expired',
    'a subdomain of the app host' => 'http://example.localhost/session-expired',
    'the app host in the path' => 'https://example.org/localhost',
    'the app host in the user info' => 'http://localhost@example.org/session-expired',
    'no host' => '///example.org/session-expired',
]);

it('does not store a `Referer` from another host as the intended URL when a panel uses an `Authenticate` middleware that extends Laravel\'s', function (): void {
    Route::post('/laravel-authenticate', fn (): string => 'OK')
        ->middleware(['panel:admin', StartSession::class, LaravelAuthenticate::class]);

    $this
        ->withHeader('Referer', 'https://example.org/session-expired')
        ->post('/laravel-authenticate')
        ->assertRedirect(Filament::getLoginUrl())
        ->assertSessionHas('url.intended', url('/'));
});

it('stores a `Referer` from the app host as the intended URL of an unauthenticated request', function (): void {
    $this
        ->withHeader('Referer', $referer = url('/posts?page=2'))
        ->post(Filament::getLogoutUrl())
        ->assertRedirect(Filament::getLoginUrl())
        ->assertSessionHas('url.intended', $referer);
});

class LaravelAuthenticate extends Authenticate
{
    protected function redirectTo(Request $request): ?string
    {
        return Filament::getLoginUrl();
    }
}

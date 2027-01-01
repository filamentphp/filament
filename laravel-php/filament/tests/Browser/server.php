<?php

// A router for PHP's built-in server that serves the pages of the shared browser tests in
// `conformance/browser/` to signed-in admins. Run it from `ui/tests/app`, whose `public/build` holds
// the frontend build, with `DB_DATABASE` naming a SQLite file. `php server.php` creates the users
// and sessions tables there and seeds admin@example.com and member@example.com, both with the
// password `password`. Then serve with
// `php -S 127.0.0.1:8000 -t public ../../../laravel-php/filament/tests/Browser/server.php`.

use Filament\FilamentServiceProvider;
use Filament\Tests\Browser\BrowserServiceProvider;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application as Laravel;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Inertia\ServiceProvider as InertiaServiceProvider;
use Orchestra\Testbench\Foundation\Application;

$public = getcwd() . '/public';
$path = PHP_SAPI === 'cli' ? null : parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (is_string($path) && $path !== '/' && is_file($public . $path)) {
    return false;
}

require __DIR__ . '/../../vendor/autoload.php';

$app = Application::create(
    resolvingCallback: static fn (Laravel $app) => $app->usePublicPath($public),
    options: ['extra' => [
        'providers' => [InertiaServiceProvider::class, FilamentServiceProvider::class, BrowserServiceProvider::class],
        'env' => ['APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=', 'SESSION_DRIVER=database', 'CACHE_STORE=array'],
    ]],
);
// Testbench uses its in-memory `testing` connection whatever `DB_CONNECTION` says, and the built-in
// server doesn't pass its environment to `env()`.
$app['config']->set(['database.default' => 'sqlite', 'database.connections.sqlite.database' => getenv('DB_DATABASE')]);

if (PHP_SAPI === 'cli') {
    Schema::create('users', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->boolean('is_admin')->default(false);
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });
    Schema::create('sessions', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->foreignId('user_id')->nullable()->index();
        $table->string('ip_address', 45)->nullable();
        $table->text('user_agent')->nullable();
        $table->longText('payload');
        $table->integer('last_activity')->index();
    });
    User::forceCreate(['name' => 'Admin', 'email' => 'admin@example.com', 'is_admin' => true, 'password' => Hash::make('password')]);
    User::forceCreate(['name' => 'Member', 'email' => 'member@example.com', 'password' => Hash::make('password')]);

    return;
}

$kernel = $app->make(Kernel::class);
$response = $kernel->handle($request = Request::capture());
$response->send();
$kernel->terminate($request, $response);

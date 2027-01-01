<?php

use Filament\FilamentServiceProvider;
use Filament\Schema;
use Orchestra\Testbench\Foundation\Application;

require $argv[1] . '/laravel-php/filament/vendor/autoload.php';

// Optional first-party plugins share the `Filament` namespace with the package.
spl_autoload_register(static function (string $class) use ($argv): void {
    if (! str_starts_with($class, 'Filament\\')) {
        return;
    }

    foreach (glob($argv[1] . '/laravel-php/*-plugin/src/' . str_replace('\\', '/', substr($class, strlen('Filament\\'))) . '.php') ?: [] as $file) {
        require_once $file;
    }
});

require __DIR__ . '/php-app.php';

$application = Application::create();
$application->register(FilamentServiceProvider::class);

$declarations = json_decode(file_get_contents($argv[3]), true, flags: JSON_THROW_ON_ERROR);
spl_autoload_register(static function (string $class) use ($declarations): void {
    if (isset($declarations[$class])) {
        require_once $declarations[$class];
    }
});

require $argv[2];

foreach (['FilamentServiceProvider', 'App\\Providers\\FilamentServiceProvider'] as $provider) {
    if (class_exists($provider, false)) {
        $application->register($provider);
    }
}

if (class_exists('StatusCard', false)) {
    Schema::validate([app(StatusCard::class)]);
}

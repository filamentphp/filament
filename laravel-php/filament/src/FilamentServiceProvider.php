<?php

namespace Filament;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class FilamentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(IconManager::class);
    }

    public function boot(): void
    {
        Blade::directive('filamentVite', static fn (string $expression): string => "<?php echo app(\\Filament\\Vite::class)->render(\$filament ?? null, {$expression}); ?>");
    }
}

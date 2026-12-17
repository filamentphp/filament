<?php

namespace Filament;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class FilamentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('filament-auth', static function (Request $request): Limit {
            /** @var string $action */
            $action = $request->route('screen');
            $email = $request->input('email');
            $key = $action === 'login' && is_string($email) ? mb_strtolower($email) : '';

            return Limit::perMinute(6)
                ->by($action . '|' . $key . '|' . $request->ip())
                ->response(static fn (Request $request, array $headers) => $request->header('X-Inertia')
                    ? back()->withErrors(['rateLimit' => 'Too many attempts. Please try again in a minute.'])
                    : response()->json(['message' => 'Too many attempts.'], 429, $headers));
        });

        Blade::directive('filamentVite', static fn (string $expression): string => "<?php echo app(\\Filament\\Vite::class)->render(\$filament ?? null, {$expression}); ?>");
    }
}

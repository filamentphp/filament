<?php

namespace Filament;

use Filament\Agents\Conversations;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\InvokingTool;

class FilamentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        foreach (glob(__DIR__ . '/../resources/lang/*', GLOB_ONLYDIR) ?: [] as $path) {
            $namespace = basename($path);
            $this->loadTranslationsFrom($path, $namespace);
            $this->publishes([$path => lang_path("vendor/{$namespace}")], "{$namespace}-translations");
        }

        Event::listen(InvokingTool::class, Conversations::authorizeTool(...));

        $this->publishesMigrations([
            __DIR__ . '/../database/stubs/create_filament_agent_conversations.php.stub' => database_path('migrations/2026_12_26_000000_create_filament_agent_conversations.php'),
        ], 'filament-agents-migrations');

        $this->publishesMigrations([
            __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php' => database_path('migrations/2026_12_21_000000_create_filament_action_receipts_table.php'),
            __DIR__ . '/../database/migrations/2026_12_22_000000_create_filament_approval_rounds_table.php' => database_path('migrations/2026_12_22_000000_create_filament_approval_rounds_table.php'),
        ], 'filament-actions-migrations');
        $this->publishesMigrations([
            __DIR__ . '/../database/migrations/2026_01_01_000000_create_filament_history_table.php' => database_path('migrations/2026_01_01_000000_create_filament_history_table.php'),
        ], 'filament-history-migrations');

        $this->publishesMigrations([
            __DIR__ . '/../database/stubs/create_filament_discussions.php.stub' => database_path('migrations/2026_12_21_000000_create_filament_discussions.php'),
        ], 'filament-discussions-migrations');
        $this->publishesMigrations([
            __DIR__ . '/../database/stubs/add_filament_discussion_origins.php.stub' => database_path('migrations/2026_12_26_000000_add_filament_discussion_origins.php'),
        ], ['filament-discussions-migrations', 'filament-discussion-origins-migration']);

        RateLimiter::for('filament-auth', static function (Request $request): Limit | array {
            /** @var string $action */
            $action = $request->route('screen');
            $response = static fn (Request $request, array $headers) => $request->header('X-Inertia')
                ? back()->withErrors(['rateLimit' => Localization::get('filament-panels::auth/messages.throttled')])
                : response()->json(['message' => Localization::get('filament-panels::auth/messages.too_many_attempts')], 429, $headers);

            if ($action === 'profile') {
                $isMethod = ! $request->hasHeader('X-Filament-Form') && $request->isJson() && $request->json()->has('component') && $request->json()->has('method');

                if ($request->hasHeader('X-Filament-Upload') || $isMethod) {
                    return [];
                }

                return [
                    Limit::perMinute(5)->by('profile|user|' . Auth::id())->response($response),
                    Limit::perMinute(5)->by('profile|ip|' . $request->ip())->response($response),
                ];
            }

            $email = $request->input('email');
            $key = $action === 'login' && is_string($email) ? mb_strtolower($email) : '';

            return Limit::perMinute(6)
                ->by($action . '|' . $key . '|' . $request->ip())
                ->response($response);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([Commands\InspectCommand::class]);
        }

        Blade::directive('filamentVite', static fn (string $expression): string => "<?php echo app(\\Filament\\Vite::class)->render(\$filament ?? null, {$expression}); ?>");
    }
}

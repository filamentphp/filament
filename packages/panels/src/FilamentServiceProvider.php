<?php

namespace Filament;

use Filament\Actions\Exports\Jobs\CreateXlsxFile;
use Filament\Actions\Exports\Jobs\ExportCompletion;
use Filament\Actions\Exports\Jobs\ExportCsv;
use Filament\Actions\Exports\Jobs\PrepareCsvExport;
use Filament\Actions\Imports\Jobs\ImportCsv;
use Filament\Auth\Http\Responses\BlockEmailChangeVerificationResponse;
use Filament\Auth\Http\Responses\Contracts\BlockEmailChangeVerificationResponse as BlockEmailChangeVerificationResponseContract;
use Filament\Auth\Http\Responses\Contracts\EmailChangeVerificationResponse as EmailChangeVerificationResponseContract;
use Filament\Auth\Http\Responses\Contracts\EmailVerificationResponse as EmailVerificationResponseContract;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as LoginResponseContract;
use Filament\Auth\Http\Responses\Contracts\LogoutResponse as LogoutResponseContract;
use Filament\Auth\Http\Responses\Contracts\PasswordResetResponse as PasswordResetResponseContract;
use Filament\Auth\Http\Responses\Contracts\RegistrationResponse as RegistrationResponseContract;
use Filament\Auth\Http\Responses\EmailChangeVerificationResponse;
use Filament\Auth\Http\Responses\EmailVerificationResponse;
use Filament\Auth\Http\Responses\LoginResponse;
use Filament\Auth\Http\Responses\LogoutResponse;
use Filament\Auth\Http\Responses\PasswordResetResponse;
use Filament\Auth\Http\Responses\RegistrationResponse;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Http\Middleware\IdentifyPageConfiguration;
use Filament\Http\Middleware\IdentifyResourceConfiguration;
use Filament\Http\Middleware\IdentifyTenant;
use Filament\Http\Middleware\SetUpPanel;
use Filament\Livewire\ScopedModelPropertiesComponentHook;
use Filament\Livewire\ValidatePanelOrigin;
use Filament\Navigation\NavigationManager;
use Filament\Queue\Middleware\RestoreExportPanel;
use Filament\Queue\Middleware\RestoreImportPanel;
use Filament\Resources\Events\ListChangedBroadcast;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Assets\Font;
use Filament\Support\Assets\Js;
use Filament\Support\Assets\Theme;
use Filament\Support\Events\RecordChanged;
use Filament\Support\Facades\FilamentAsset;
use Filament\View\LegacyComponents;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\ComponentContext;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

use function Livewire\store;

class FilamentServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-panels')
            ->hasCommands([
                Commands\CacheComponentsCommand::class,
                Commands\ClearCachedComponentsCommand::class,
                Commands\MakeClusterCommand::class,
                Commands\MakePageCommand::class,
                Commands\MakePanelCommand::class,
                Commands\MakeRelationManagerCommand::class,
                Commands\MakeResourceCommand::class,
                Commands\MakeThemeCommand::class,
                Commands\MakeUserCommand::class,
            ])
            ->hasRoutes('web')
            ->hasTranslations()
            ->hasViews();
    }

    public function packageRegistered(): void
    {
        $this->app->scoped('filament', function (): FilamentManager {
            return new FilamentManager;
        });

        $this->app->alias('filament', FilamentManager::class);

        $this->app->singleton(PanelRegistry::class, function (): PanelRegistry {
            return new PanelRegistry;
        });

        $this->app->scoped(NavigationManager::class, function (): NavigationManager {
            return new NavigationManager;
        });

        $this->app->scoped(ValidatePanelOrigin::class);

        $this->app->bind(BlockEmailChangeVerificationResponseContract::class, BlockEmailChangeVerificationResponse::class);
        $this->app->bind(EmailChangeVerificationResponseContract::class, EmailChangeVerificationResponse::class);
        $this->app->bind(EmailVerificationResponseContract::class, EmailVerificationResponse::class);
        $this->app->bind(LoginResponseContract::class, LoginResponse::class);
        $this->app->bind(LogoutResponseContract::class, LogoutResponse::class);
        $this->app->bind(PasswordResetResponseContract::class, PasswordResetResponse::class);
        $this->app->bind(RegistrationResponseContract::class, RegistrationResponse::class);

        app(Router::class)->aliasMiddleware('panel', SetUpPanel::class);
        app(Router::class)->aliasMiddleware('resource-configuration', IdentifyResourceConfiguration::class);
        app(Router::class)->aliasMiddleware('page-configuration', IdentifyPageConfiguration::class);

        $this->app->booting(static function (): void {
            app('livewire')->componentHook(app(ScopedModelPropertiesComponentHook::class));
        });

        foreach ([
            ImportCsv::class => RestoreImportPanel::class,
            PrepareCsvExport::class => RestoreExportPanel::class,
            ExportCsv::class => RestoreExportPanel::class,
            CreateXlsxFile::class => RestoreExportPanel::class,
            ExportCompletion::class => RestoreExportPanel::class,
        ] as $jobClass => $middlewareClass) {
            $this->app->resolving($jobClass, static function (ImportCsv | PrepareCsvExport | ExportCsv | CreateXlsxFile | ExportCompletion $job) use ($middlewareClass): void {
                $panel = Filament::getCurrentPanel();

                // Preparation must preserve an absent panel so its chunks cannot inherit the worker's panel.
                if ((! $panel) && (! $job instanceof PrepareCsvExport)) {
                    return;
                }

                $job->through([
                    ...$job->middleware,
                    app($middlewareClass, [
                        'panelId' => $panel?->getId(),
                        'tenantId' => $panel?->hasTenancy() ? Filament::getTenant()?->getKey() : null,
                    ]),
                ]);
            });
        }
    }

    public function packageBooted(): void
    {
        ValidatePanelOrigin::register();

        Event::listen(RecordChanged::class, ListChangedBroadcast::dispatchForRecordChange(...));

        Livewire::listen('call', static function (Component $component, string $method, array $parameters, ComponentContext $context, callable $returnEarly, array $metadata): ?callable {
            if ((! ($component instanceof EditRecord)) || ($method !== 'save')) {
                return null;
            }

            unset($context->effects['filamentRecordSave']);

            $operationId = $metadata['filamentRecordSave'] ?? null;

            if ((! is_string($operationId)) || (! preg_match('/\A[a-f0-9]{32}\z/', $operationId))) {
                return null;
            }

            store($component)->set('recordSaveOperation', ['id' => $operationId, 'channel' => $component->getRecordBroadcastChannel()]);
            store($component)->set('recordSaveSucceeded', false);

            return static function () use ($component, $context, $operationId): void {
                if (store($component)->get('recordSaveSucceeded')) {
                    // The save response replaces the otherwise redundant page
                    // refresh, including its heading and browser title.
                    if (! store($component)->has('redirect')) {
                        $component->forceRender();
                    }

                    $context->addEffect('filamentRecordSave', ['id' => $operationId, 'title' => $component->getBrowserTitle()]);
                }

                store($component)->unset('recordSaveOperation');
                store($component)->unset('recordSaveSucceeded');
            };
        });

        Livewire::listen('hydrate', static function (Component $component, array $memo): void {
            // Livewire skips lifecycle hooks for lazy components that have not mounted yet.
            if (($component instanceof RelationManager) && (($memo['lazyLoaded'] ?? null) === false)) {
                $component->bootCanAuthorizeAccess();
            }
        });

        RateLimiter::for(
            'filament:auth',
            static fn (): Limit => Limit::perMinute(6)
                ->by(Filament::getUserScopedAuthIdentifier()),
        );

        Blade::components([
            LegacyComponents\PageComponent::class => 'filament::page',
            LegacyComponents\WidgetComponent::class => 'filament::widget',
        ]);

        FilamentAsset::register([
            Font::make('inter', __DIR__ . '/../dist/fonts/inter'),
            Js::make('app', __DIR__ . '/../dist/index.js')->core(),
            Js::make('echo', __DIR__ . '/../dist/echo.js')->core(),
            Theme::make('app', __DIR__ . '/../dist/theme.css'),
        ], 'filament/filament');

        Livewire::addPersistentMiddleware([
            Authenticate::class,
            AuthenticateSession::class,
            \Illuminate\Session\Middleware\AuthenticateSession::class,
            DisableBladeIconComponents::class,
            DispatchServingFilamentEvent::class,
            IdentifyPageConfiguration::class,
            IdentifyResourceConfiguration::class,
            IdentifyTenant::class,
            SetUpPanel::class,
        ]);

        // Register panels if they have not been registered already,
        // by executing pending `resolving()` callbacks.
        app(PanelRegistry::class);

        Filament::serving(function (): void {
            Filament::setServingStatus();
        });

        if ($this->app->runningInConsole()) {
            foreach (app(Filesystem::class)->files(__DIR__ . '/../stubs/') as $file) {
                $this->publishes([
                    $file->getRealPath() => base_path("stubs/filament/{$file->getFilename()}"),
                ], 'filament-stubs');
            }
        }
    }
}

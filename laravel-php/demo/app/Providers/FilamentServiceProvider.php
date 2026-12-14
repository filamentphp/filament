<?php

namespace App\Providers;

use App\Filament\Billing;
use App\Filament\Contact;
use App\Filament\Dashboard;
use App\Filament\FileUploads;
use App\Filament\Posts;
use App\Filament\Projects;
use App\Filament\Publishing;
use App\Filament\Sections;
use App\Filament\Settings;
use App\Filament\Site;
use App\Filament\Teams;
use Filament\Page;
use Filament\Panel;
use Illuminate\Support\ServiceProvider;

class FilamentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Panel::make('admin')
            ->brandName('Admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->pages([
                Dashboard::class,
                Sections::class,
                Site::class,
                Contact::class,
                Publishing::class,
                Billing::class,
                Teams::class,
                Projects::class,
                FileUploads::class,
                Settings::class,
            ])
            ->register();

        Panel::make('app')
            ->brandName('App')
            ->middleware(['auth'])
            ->pages([Page::make('dashboard')->title('Dashboard'), Posts::class])
            ->register();
    }
}

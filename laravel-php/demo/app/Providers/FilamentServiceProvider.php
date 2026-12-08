<?php

namespace App\Providers;

use Filament\Laravel\Page;
use Filament\Laravel\Panel;
use Filament\Laravel\Schema\Section;
use Filament\Laravel\Schema\Text;
use Illuminate\Support\ServiceProvider;

class FilamentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Panel::make('admin')
            ->brandName('Acme Admin')
            ->pages([
                Page::make('dashboard')
                    ->title('Dashboard')
                    ->schema([
                        Section::make('Welcome')
                            ->description('Your workspace, built with Laravel PHP.')
                            ->schema([
                                Text::make('Choose a page from the navigation to get started.'),
                            ]),
                    ]),
                Page::make('settings')
                    ->title('Settings')
                    ->schema([
                        Section::make('Site settings')
                            ->description('Configuration for your workspace.')
                            ->schema([
                                Text::make('Panels and schemas use the same React components as Filament for Laravel Rust and Laravel Go.'),
                            ]),
                    ]),
            ])
            ->register();
    }
}

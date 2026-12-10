<?php

namespace App\Livewire\Panels\Navigation;

use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class BadgeColor extends Page
{
    protected string $view = 'livewire.panels.navigation.empty';

    public function mount(): void
    {
        filament()
            ->getCurrentPanel()
            ->navigation(function (NavigationBuilder $builder): NavigationBuilder {
                return $builder->items([
                    NavigationItem::make('Dashboard')
                        ->icon(Heroicon::OutlinedHome)
                        ->url('#'),
                    NavigationItem::make('Orders')
                        ->icon(Heroicon::OutlinedShoppingCart)
                        ->badge(32, 'warning')
                        ->url('#'),
                    NavigationItem::make('Products')
                        ->icon(Heroicon::OutlinedShoppingBag)
                        ->url('#'),
                    NavigationItem::make('Customers')
                        ->icon(Heroicon::OutlinedUserGroup)
                        ->url('#'),
                ]);
            });
    }
}

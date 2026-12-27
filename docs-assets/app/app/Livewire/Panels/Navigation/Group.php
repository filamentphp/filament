<?php

namespace App\Livewire\Panels\Navigation;

use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class Group extends Page
{
    protected string $view = 'livewire.panels.navigation.empty';

    public function mount(): void
    {
        filament()
            ->getCurrentPanel()
            ->navigation(function (NavigationBuilder $builder): NavigationBuilder {
                return $builder
                    ->items([
                        NavigationItem::make('Dashboard')
                            ->icon(Heroicon::OutlinedHome)
                            ->isActiveWhen(static fn (): bool => true)
                            ->url('#'),
                    ])
                    ->groups([
                        NavigationGroup::make('Shop')
                            ->items([
                                NavigationItem::make('Products')
                                    ->icon(Heroicon::OutlinedShoppingBag)
                                    ->url('#'),
                                NavigationItem::make('Orders')
                                    ->icon(Heroicon::OutlinedShoppingCart)
                                    ->url('#'),
                                NavigationItem::make('Customers')
                                    ->icon(Heroicon::OutlinedUserGroup)
                                    ->url('#'),
                            ]),
                        NavigationGroup::make('Settings')
                            ->items([
                                NavigationItem::make('General')
                                    ->icon(Heroicon::OutlinedCog6Tooth)
                                    ->url('#'),
                                NavigationItem::make('Integrations')
                                    ->icon(Heroicon::OutlinedBolt)
                                    ->url('#'),
                            ]),
                    ]);
            });
    }
}

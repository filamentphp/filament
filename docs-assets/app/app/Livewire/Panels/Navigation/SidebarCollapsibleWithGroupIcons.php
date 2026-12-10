<?php

namespace App\Livewire\Panels\Navigation;

use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class SidebarCollapsibleWithGroupIcons extends Page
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
                            ->icon(Heroicon::OutlinedShoppingCart)
                            ->items([
                                NavigationItem::make('Products')
                                    ->icon(Heroicon::OutlinedShoppingBag)
                                    ->url('#'),
                                NavigationItem::make('Orders')
                                    ->icon(Heroicon::OutlinedClipboardDocumentList)
                                    ->url('#'),
                                NavigationItem::make('Customers')
                                    ->icon(Heroicon::OutlinedUserGroup)
                                    ->url('#'),
                            ]),
                        NavigationGroup::make('Content')
                            ->icon(Heroicon::OutlinedPencilSquare)
                            ->items([
                                NavigationItem::make('Posts')
                                    ->icon(Heroicon::OutlinedDocumentText)
                                    ->url('#'),
                                NavigationItem::make('Pages')
                                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                                    ->url('#'),
                            ]),
                    ]);
            })
            ->sidebarCollapsibleOnDesktop();
    }
}

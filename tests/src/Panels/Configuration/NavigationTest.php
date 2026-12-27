<?php

use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Filament\Tests\Fixtures\Pages\ConfigurableSettings;
use Filament\Tests\Fixtures\Resources\Posts\ConfigurablePostResource;
use Filament\Tests\Fixtures\Resources\Posts\Pages\ListConfigurablePosts;
use Filament\Tests\Panels\Configuration\TestCase;
use Illuminate\Contracts\Support\Htmlable;

uses(TestCase::class);

it('includes the navigation hierarchy in breadcrumbs for the active page and resource configurations', function (): void {
    Filament::getCurrentOrDefaultPanel()->breadcrumbs(hasNavigationHierarchy: true);

    Filament::forPageConfiguration(ConfigurableSettings::class, 'general');

    expect(app(ConfigurableSettings::class)->getBreadcrumbs())->toBe([
        'Settings',
        'Configurable Settings',
    ]);

    Filament::setCurrentPageConfigurationKey(null);
    Filament::forResourceConfiguration(ConfigurablePostResource::class, 'archived');

    expect(app(ListConfigurablePosts::class)->getResourceBreadcrumbs())->toBe([
        'Archive',
        ConfigurablePostResource::getUrl() => 'Posts',
    ]);
});

describe('resource configuration navigation', function (): void {
    it('registers separate navigation items for each resource configuration', function (): void {
        $navigation = Filament::getNavigation();

        $items = collect($navigation)
            ->flatMap(fn ($group) => $group->getItems())
            ->filter(fn (NavigationItem $item): bool => str_contains($item->getUrl(), 'posts'))
            ->values();

        expect($items)->toHaveCount(3);

        $urls = $items->map(fn (NavigationItem $item): ?string => $item->getUrl())->all();

        expect($urls)->toContain(ConfigurablePostResource::getUrl());
        expect($urls)->toContain(ConfigurablePostResource::getUrl(configuration: 'featured'));
        expect($urls)->toContain(ConfigurablePostResource::getUrl(configuration: 'archived'));
    });

    it('registers separate navigation items for each resource configuration when one is active', function (): void {
        $defaultUrl = ConfigurablePostResource::getUrl();

        ConfigurablePostResource::withConfiguration('featured', static function () use ($defaultUrl): void {
            $items = collect(Filament::getNavigation())
                ->flatMap(static fn ($group) => $group->getItems())
                ->filter(static fn (NavigationItem $item): bool => str_contains($item->getUrl(), 'posts'))
                ->values();

            expect($items)->toHaveCount(3);

            $urls = $items->map(static fn (NavigationItem $item): ?string => $item->getUrl())->all();

            expect($urls)->toContain($defaultUrl);
            expect($urls)->toContain(ConfigurablePostResource::getUrl(configuration: 'featured'));
            expect($urls)->toContain(ConfigurablePostResource::getUrl(configuration: 'archived'));

            expect(ConfigurablePostResource::getConfiguration()?->getKey())->toBe('featured');
        });
    });

    it('preserves the active resource configuration key when mounting navigation', function (): void {
        Filament::forResourceConfiguration(ConfigurablePostResource::class, 'featured');

        Filament::getNavigation();

        expect(Filament::getCurrentResourceConfigurationKey())->toBe('featured');
    });

    it('shows correct navigation labels for resource configurations', function (): void {
        $navigation = Filament::getNavigation();

        $items = collect($navigation)
            ->flatMap(fn ($group) => $group->getItems())
            ->filter(fn (NavigationItem $item): bool => str_contains($item->getUrl(), 'posts'))
            ->values();

        $labels = $items->map(fn (NavigationItem $item): string | Htmlable => $item->getLabel())->all();

        expect($labels)->toContain('Posts');
        expect($labels)->toContain('Featured Posts');
        expect($labels)->toContain('Archived Posts');
    });

    it('places resource configuration navigation items in correct groups', function (): void {
        $navigation = Filament::getNavigation();

        $groupsWithPosts = collect($navigation)
            ->filter(function ($group) {
                return collect($group->getItems())
                    ->filter(fn (NavigationItem $item): bool => str_contains($item->getUrl(), 'posts'))
                    ->isNotEmpty();
            })
            ->map(fn ($group) => $group->getLabel())
            ->values()
            ->all();

        expect($groupsWithPosts)->toContain('Blog');
        expect($groupsWithPosts)->toContain('Featured Content');
        expect($groupsWithPosts)->toContain('Archive');
    });
});

describe('page configuration navigation', function (): void {
    it('registers separate navigation items for each page configuration', function (): void {
        $navigation = Filament::getNavigation();

        $items = collect($navigation)
            ->flatMap(fn ($group) => $group->getItems())
            ->filter(fn (NavigationItem $item): bool => str_contains($item->getUrl(), 'settings'))
            ->values();

        expect($items)->toHaveCount(3);

        $urls = $items->map(fn (NavigationItem $item): ?string => $item->getUrl())->all();

        expect($urls)->toContain(ConfigurableSettings::getUrl());
        expect($urls)->toContain(ConfigurableSettings::withConfiguration('general', fn (): string => ConfigurableSettings::getUrl()));
        expect($urls)->toContain(ConfigurableSettings::withConfiguration('advanced', fn (): string => ConfigurableSettings::getUrl()));
    });

    it('registers separate navigation items for each page configuration when one is active', function (): void {
        $defaultUrl = ConfigurableSettings::getUrl();

        ConfigurableSettings::withConfiguration('general', static function () use ($defaultUrl): void {
            $items = collect(Filament::getNavigation())
                ->flatMap(static fn ($group) => $group->getItems())
                ->filter(static fn (NavigationItem $item): bool => str_contains($item->getUrl(), 'settings'))
                ->values();

            expect($items)->toHaveCount(3);

            $urls = $items->map(static fn (NavigationItem $item): ?string => $item->getUrl())->all();

            expect($urls)->toContain($defaultUrl);
            expect($urls)->toContain(ConfigurableSettings::getUrl(configuration: 'general'));
            expect($urls)->toContain(ConfigurableSettings::getUrl(configuration: 'advanced'));

            expect(ConfigurableSettings::getConfiguration()?->getKey())->toBe('general');
        });
    });

    it('preserves the active page configuration key when mounting navigation', function (): void {
        Filament::forPageConfiguration(ConfigurableSettings::class, 'general');

        Filament::getNavigation();

        expect(Filament::getCurrentPageConfigurationKey())->toBe('general');
    });

    it('shows correct navigation labels for page configurations', function (): void {
        $navigation = Filament::getNavigation();

        $items = collect($navigation)
            ->flatMap(fn ($group) => $group->getItems())
            ->filter(fn (NavigationItem $item): bool => str_contains($item->getUrl(), 'settings'))
            ->values();

        $labels = $items->map(fn (NavigationItem $item): string | Htmlable => $item->getLabel())->all();

        expect($labels)->toContain('Configurable Settings');
        expect($labels)->toContain('General Settings');
        expect($labels)->toContain('Advanced Settings');
    });

    it('places page configuration navigation items in correct groups', function (): void {
        $navigation = Filament::getNavigation();

        $settingsGroup = collect($navigation)
            ->first(fn ($group): bool => $group->getLabel() === 'Settings');

        expect($settingsGroup)->not->toBeNull();

        $items = collect($settingsGroup->getItems())
            ->filter(fn (NavigationItem $item): bool => str_contains($item->getUrl(), 'settings'))
            ->values();

        expect($items)->toHaveCount(2);

        $labels = $items->map(fn (NavigationItem $item): string | Htmlable => $item->getLabel())->all();

        expect($labels)->toContain('General Settings');
        expect($labels)->toContain('Advanced Settings');
    });
});

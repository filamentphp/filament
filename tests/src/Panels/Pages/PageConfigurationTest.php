<?php

use Filament\Facades\Filament;
use Filament\Tests\Fixtures\Pages\ConfigurableSettings;
use Filament\Tests\Fixtures\Pages\ConfigurableSettingsConfiguration;
use Filament\Tests\Panels\Configuration\TestCase;
use Livewire\Livewire;

uses(TestCase::class);

describe('registration', function (): void {
    it('can register page configurations', function (): void {
        $configurations = Filament::getCurrentOrDefaultPanel()->getPageConfigurations();

        expect($configurations)->toHaveCount(2);

        $keys = collect($configurations)->map(fn ($configuration) => $configuration->getKey())->all();

        expect($keys)->toContain('general');
        expect($keys)->toContain('advanced');
    });

    it('can register default page without configuration', function (): void {
        $pages = Filament::getPages();

        expect($pages)->toContain(ConfigurableSettings::class);
    });

    it('can generate different slugs for each configuration', function (): void {
        Filament::forPageConfiguration(ConfigurableSettings::class, 'general');
        expect(ConfigurableSettings::getSlug())->toBe('general-settings');
        Filament::setCurrentPageConfigurationKey(null);

        Filament::forPageConfiguration(ConfigurableSettings::class, 'advanced');
        expect(ConfigurableSettings::getSlug())->toBe('advanced-settings');
        Filament::setCurrentPageConfigurationKey(null);
    });
});

describe('configuration access', function (): void {
    it('can access configuration using `getConfiguration()`', function (): void {
        expect(ConfigurableSettings::getConfiguration())->toBeNull();

        $panel = Filament::getCurrentOrDefaultPanel();
        $generalConfiguration = $panel->getPageConfiguration(ConfigurableSettings::class, 'general');

        Filament::setCurrentPageConfigurationKey('general');

        expect(ConfigurableSettings::getConfiguration())->toBe($generalConfiguration);
        expect(ConfigurableSettings::hasConfiguration())->toBeTrue();

        Filament::setCurrentPageConfigurationKey(null);
    });

    it('can use `withConfiguration()` to execute callback in configuration context', function (): void {
        $result = ConfigurableSettings::withConfiguration('general', function (): ?string {
            $configuration = ConfigurableSettings::getConfiguration();

            return $configuration?->getKey();
        });

        expect($result)->toBe('general');

        expect(ConfigurableSettings::getConfiguration())->toBeNull();
    });
});

describe('URLs and rendering', function (): void {
    it('can generate URLs for specific configurations', function (): void {
        $defaultUrl = ConfigurableSettings::getUrl();
        $generalUrl = ConfigurableSettings::getUrl(configuration: 'general');
        $advancedUrl = ConfigurableSettings::getUrl(configuration: 'advanced');

        expect($defaultUrl)->toContain('/configurable-settings');
        expect($generalUrl)->toContain('/general-settings');
        expect($advancedUrl)->toContain('/advanced-settings');
    });

    it('can render page with configuration context', function (): void {
        Filament::forPageConfiguration(ConfigurableSettings::class, 'general');

        Livewire::test(ConfigurableSettings::class)
            ->assertSuccessful()
            ->assertSet('settingsCategory', 'general');

        Filament::setCurrentPageConfigurationKey(null);

        Filament::forPageConfiguration(ConfigurableSettings::class, 'advanced');

        Livewire::test(ConfigurableSettings::class)
            ->assertSuccessful()
            ->assertSet('settingsCategory', 'advanced');

        Filament::setCurrentPageConfigurationKey(null);
    });
});

describe('navigation properties', function (): void {
    it('can get navigation label from configuration', function (): void {
        expect(ConfigurableSettings::getNavigationLabel())->toBe('Configurable Settings');

        Filament::forPageConfiguration(ConfigurableSettings::class, 'general');
        expect(ConfigurableSettings::getNavigationLabel())->toBe('General Settings');
        Filament::setCurrentPageConfigurationKey(null);

        Filament::forPageConfiguration(ConfigurableSettings::class, 'advanced');
        expect(ConfigurableSettings::getNavigationLabel())->toBe('Advanced Settings');
        Filament::setCurrentPageConfigurationKey(null);
    });

    it('can get navigation group from configuration', function (): void {
        expect(ConfigurableSettings::getNavigationGroup())->toBeNull();

        Filament::forPageConfiguration(ConfigurableSettings::class, 'general');
        expect(ConfigurableSettings::getNavigationGroup())->toBe('Settings');
        Filament::setCurrentPageConfigurationKey(null);

        Filament::forPageConfiguration(ConfigurableSettings::class, 'advanced');
        expect(ConfigurableSettings::getNavigationGroup())->toBe('Settings');
        Filament::setCurrentPageConfigurationKey(null);
    });

    it('can get navigation sort from configuration', function (): void {
        expect(ConfigurableSettings::getNavigationSort())->toBe(2);

        Filament::forPageConfiguration(ConfigurableSettings::class, 'general');
        expect(ConfigurableSettings::getNavigationSort())->toBe(1);
        Filament::setCurrentPageConfigurationKey(null);

        Filament::forPageConfiguration(ConfigurableSettings::class, 'advanced');
        expect(ConfigurableSettings::getNavigationSort())->toBe(2);
        Filament::setCurrentPageConfigurationKey(null);
    });
});

describe('configuration factories and properties', function (): void {
    it('throws an `Exception` when using `withConfiguration()` with an unknown key', function (): void {
        ConfigurableSettings::withConfiguration('unknown', fn () => null);
    })->throws(Exception::class, "Configuration 'unknown' not found for page");

    it('can access configuration properties', function (): void {
        $panel = Filament::getCurrentOrDefaultPanel();
        $configurations = $panel->getPageConfigurations();

        $generalConfiguration = collect($configurations)->first(fn ($configuration): bool => $configuration->getKey() === 'general');

        /** @var ConfigurableSettingsConfiguration $generalConfiguration */
        expect($generalConfiguration->getSettingsCategory())->toBe('general');

        $advancedConfiguration = collect($configurations)->first(fn ($configuration): bool => $configuration->getKey() === 'advanced');

        /** @var ConfigurableSettingsConfiguration $advancedConfiguration */
        expect($advancedConfiguration->getSettingsCategory())->toBe('advanced');
    });

    it('can use `make()` factory method to create configuration', function (): void {
        $configuration = ConfigurableSettings::make('test')
            ->slug('test-settings')
            ->navigationLabel('Test Settings')
            ->settingsCategory('test');

        expect($configuration)->toBeInstanceOf(ConfigurableSettingsConfiguration::class);
        expect($configuration->getKey())->toBe('test');
        expect($configuration->getSlug())->toBe('test-settings');
        expect($configuration->getNavigationLabel())->toBe('Test Settings');
        expect($configuration->getSettingsCategory())->toBe('test');
    });
});

describe('URL configuration context', function (): void {
    it('preserves configuration context when calling `getUrl()` for a different configuration', function (): void {
        Filament::forPageConfiguration(ConfigurableSettings::class, 'general');

        expect(ConfigurableSettings::getConfiguration()?->getKey())->toBe('general');

        $advancedUrl = ConfigurableSettings::getUrl(configuration: 'advanced');

        expect(ConfigurableSettings::getConfiguration()?->getKey())->toBe('general');
        expect($advancedUrl)->toContain('/advanced-settings');

        Filament::setCurrentPageConfigurationKey(null);
    });

    it('preserves `null` configuration context when calling `getUrl()` with configuration', function (): void {
        expect(ConfigurableSettings::getConfiguration())->toBeNull();

        $generalUrl = ConfigurableSettings::getUrl(configuration: 'general');

        expect(ConfigurableSettings::getConfiguration())->toBeNull();
        expect($generalUrl)->toContain('/general-settings');
    });
});

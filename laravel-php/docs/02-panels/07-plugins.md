---
title: Plugins
---

## Introduction

A plugin bundles a Composer package's resources, pages and components for the panels that use it. Installing the package doesn't enable the plugin anywhere. You add it to each panel that should use it, and configure it separately in each.

A package may also offer its components on their own, such as a [custom field](../forms/custom-fields#shipping-a-custom-field-in-a-package), which you use directly in your schemas without a plugin.

## Creating a plugin class

A plugin class implements `Filament\Contracts\Plugin` with three methods:

- `getId()` returns a unique identifier among the panel's plugins. Make it specific enough not to clash with other packages.
- `register()` configures the panel when you add the plugin, such as registering [resources](../resources/overview) and [pages](pages).
- `boot()` runs on each request to a panel that uses the plugin, before the request is handled.

```php
namespace Acme\Billing;

use Acme\Billing\Pages\Revenue;
use Filament\Contracts\Plugin;
use Filament\Panel;

class BillingPlugin implements Plugin
{
    public function getId(): string
    {
        return 'billing';
    }

    public function register(Panel $panel): void
    {
        $panel
            ->resources([InvoiceResource::class])
            ->pages([Revenue::class]);
    }

    public function boot(Panel $panel): void
    {
        //
    }
}
```

Registering a plugin keeps the panel's own resources and pages. Inside `register()`, `pages()` sets the plugin's pages, and the panel's own `pages()` call doesn't remove them. The navigation lists the panel's pages first, then each plugin's in the order you added them, unless the pages [set a sort](navigation#sorting-navigation-items).

Use the same [page access checks](navigation#authorizing-access-to-a-page) on plugin pages as on the panel's own pages.

## Adding a plugin to a panel

Pass an instance of the plugin class to `plugin()` on each panel that should use it:

```php
use Acme\Billing\BillingPlugin;
use Filament\Panel;

Panel::make('admin')
    ->plugin(new BillingPlugin())
    ->register();
```

To add several at once, pass them to `plugins()`. A panel can only have one plugin with each ID.

### Fluently instantiating the plugin class

Add a `make()` method that resolves the plugin from the container, so apps can configure it fluently and bind a different implementation:

```php
public static function make(): static
{
    return app(static::class);
}
```

Apps can now call `BillingPlugin::make()`:

```php
use Acme\Billing\BillingPlugin;
use Filament\Panel;

Panel::make('admin')
    ->plugin(BillingPlugin::make())
    ->register();
```

## Configuring a plugin per panel

Give the plugin a setter and a getter for each option, and store the value in a property. Since each panel gets its own instance, each can configure it differently:

```php
protected string $currency = 'USD';

public function currency(string $currency): static
{
    $this->currency = $currency;

    return $this;
}

public function getCurrency(): string
{
    return $this->currency;
}
```

`register()` runs after the app configures the plugin, so it can read these options:

```php
use Acme\Billing\BillingPlugin;
use Filament\Panel;

Panel::make('admin')
    ->plugin(BillingPlugin::make()->currency('GBP'))
    ->register();

Panel::make('shop')
    ->plugin(BillingPlugin::make()->currency('EUR'))
    ->register();
```

### Reading settings on the current panel

Pass the plugin's ID to `filament()`, such as `filament('billing')`, to get its instance on the panel handling the current request. Outside a panel request, it throws an exception. `filament()->hasPlugin('billing')` checks whether the current panel uses the plugin, and a panel's own `getPlugin()` and `hasPlugin()` check that panel.

For type safety, add a static `get()` method to the plugin class:

```php
public static function get(): static
{
    /** @var static */
    return filament(app(static::class)->getId());
}
```

The plugin's resources, pages and components can now read the current panel's settings, such as in a field callback:

```php
use Acme\Billing\BillingPlugin;
use Acme\Billing\Forms\AmountInput;

AmountInput::make('amount')
    ->currency(fn (): string => BillingPlugin::get()->getCurrency());
```

## Shipping components with a plugin

Ship the React half of the plugin's custom components in a `ui` directory beside its `composer.json`, as the [UI documentation](../../../ui/docs/03-custom-components.md#shipping-components-in-a-package) explains. Apps list it in their Vite plugin's [`packages` option](../../../ui/docs/01-overview.md#copying-filament-packages), and import its CSS in the [theme](themes) of each panel that uses it.

Load the package's migrations, routes and other Laravel features from its own service provider, as for any [Laravel package](https://laravel.com/docs/packages). They don't depend on which panels use the plugin.

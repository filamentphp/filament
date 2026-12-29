---
title: Plugins
---

## Introduction

A plugin bundles a crate's resources, pages and components for the panels that use it. Installing the crate doesn't enable the plugin anywhere. You add it to each panel that should use it, and configure it separately in each.

A crate may also offer its components on their own, such as a [custom field](../forms/custom-fields#shipping-a-custom-field-in-a-package), which you use directly in your schemas without a plugin.

## Creating a plugin

A plugin is a type that implements `filament::Plugin`. The type identifies the plugin among the panel's plugins. Its `register()` method receives the panel when you add the plugin, and returns it configured, such as with [resources](../resources/overview) and [pages](pages):

```rust
use filament::resources::{RegisteredResource, Resource};
use filament::{Page, Panel, Plugin};
use laravel::auth::Authenticatable;

use crate::invoices::{self, Invoice};

pub struct Billing;

impl Billing {
    pub fn new() -> Self {
        Self
    }
}

impl<User: Authenticatable, Tenant> Plugin<User, Tenant> for Billing
where
    RegisteredResource<Tenant>: From<Resource<Invoice, User>>,
{
    fn register(&self, panel: Panel<User, Tenant>) -> Panel<User, Tenant> {
        panel
            .resources([invoices::resource::<User>()])
            .pages([Page::new("revenue")])
    }
}
```

Being generic over `User` and `Tenant` lets the plugin serve any panel with a [signed-in user](authentication), including [tenant panels](tenancy), where its resources are scoped to the tenant unless they call `scope_to_tenant(false)`. The `where` clause needs one bound for each resource type the plugin registers.

Registering a plugin keeps the panel's own resources and pages. Inside `register()`, `pages()` sets the plugin's pages, and the panel's own `pages()` call doesn't remove them. The navigation lists the panel's pages first, then each plugin's in the order you added them, unless the pages [set a sort](navigation#sorting-navigation-items).

Use the same [page access checks](navigation#authorizing-access-to-a-page) on plugin pages as on the panel's own pages.

## Adding a plugin to a panel

Pass a new instance of the plugin to `plugin()` on each panel that should use it:

```rust
use acme_billing::Billing;
use filament::Panel;

use crate::models::User;

Panel::new("admin")
    .login::<User>()
    .can_access_panel(true)
    .plugin(Billing::new())
```

`register()` runs immediately. A panel can only have one plugin of each type, and adding a second one panics.

## Configuring a plugin per panel

Give the plugin a field for each option, with its default in `new()`, and a builder method that sets it. Since each panel gets its own instance, each can configure it differently:

```rust
pub struct Billing {
    currency: String,
}

impl Billing {
    pub fn new() -> Self {
        Self {
            currency: "USD".to_owned(),
        }
    }

    pub fn currency(mut self, currency: impl Into<String>) -> Self {
        self.currency = currency.into();
        self
    }
}
```

`register()` runs after the app configures the plugin, so it can read these options:

```rust
use acme_billing::Billing;
use filament::Panel;

use crate::models::User;

Panel::new("admin")
    .login::<User>()
    .can_access_panel(true)
    .plugin(Billing::new().currency("GBP"));

Panel::new("shop")
    .login::<User>()
    .can_access_panel(true)
    .plugin(Billing::new().currency("EUR"));
```

### Reading settings on the current panel

Pass the plugin's type to `context.plugin()`, such as `context.plugin::<Billing>()`, to get its instance on the panel handling the current request. It returns `None` when that panel doesn't use the plugin.

The plugin's resources, pages and components can read the current panel's settings, such as in a field callback:

```rust
use filament::Context;
use laravel::OrAbort;

use crate::Billing;
use crate::forms::AmountInput;

AmountInput::new("amount")
    .currency(|context: Context| async move {
        let billing = context.plugin::<Billing>().or_abort(404)?;

        Ok(billing.currency.clone())
    })
```

## Setting up each request

To run code on each request to a panel that uses the plugin, before the request is handled, add [middleware](overview#protecting-a-panel) in `register()`, passing it the plugin's settings. It runs only on that panel's routes, including its resource API after authentication:

```rust
use filament::{Panel, Plugin};
use laravel::http::{Middleware, Next, Request, Response};

pub struct Billing {
    currency: String,
}

#[derive(Clone)]
struct SetUpBilling {
    currency: String,
}

impl Middleware for SetUpBilling {
    async fn handle(&self, request: Request, next: Next) -> laravel::Result<Response> {
        // Use `self.currency`...

        Ok(next.run(request).await)
    }
}

impl<User, Tenant> Plugin<User, Tenant> for Billing {
    fn register(&self, panel: Panel<User, Tenant>) -> Panel<User, Tenant> {
        panel.middleware(SetUpBilling {
            currency: self.currency.clone(),
        })
    }
}
```

## Shipping components with a plugin

Ship the React half of the plugin's custom components in a `ui` directory beside its `Cargo.toml`, as the [UI documentation](../../../ui/docs/03-custom-components.md#shipping-components-in-a-package) explains. Apps list the crate's name in their Vite plugin's [`packages` option](../../../ui/docs/01-overview.md#copying-filament-packages), and import its CSS in the [theme](themes) of each panel that uses it.

Register the crate's migrations and other Laravel features from its own service provider, such as with `app.migrations().add(migrations())` in its `register()`, and have apps add it beside their panels. They don't depend on which panels use the plugin.

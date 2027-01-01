---
title: Pages
---

## Introduction

A page is served at its panel's path followed by its slug, such as `/admin/settings`. Add pages to a panel with [`pages()`](overview).

Use `content()` to compose a page from [schema components](../schemas/overview):

```rust
use filament::Page;
use filament::schemas::{Section, Text};

Page::new("dashboard")
    .content([Section::new("Welcome")
        .description("Everything you need to run the site.")
        .schema([Text::new("Choose a page from the navigation to get started.")])])
```

Filament renders pages registered through `pages()` with `filament/Page`, so you don't need to write a React page.

To [set the layout](../schemas/layouts#grid-system), pass a `Schema` to `content()` instead of a list, such as `Schema::new([...]).columns(2)`. Components of different types, such as a text and a [form](../forms/overview), [share a list as a tuple](../schemas/overview#sharing-a-state-path-between-fields):

```rust
use filament::Page;
use filament::forms::{Form, TextInput};
use filament::schemas::Text;

Page::new("settings")
    .content((
        Text::new("These settings apply to the whole site."),
        Form::new("settings")
            .schema([TextInput::new("site_name")]),
    ))
```

## Using a simple page

Use `Page::simple()` to fill the screen without the panel navigation or page header. Add it alongside other pages in `pages()`:

```rust
use filament::schemas::{Center, SimpleHeader};
use filament::{Page, Panel, Width};

Panel::new("admin")
    .pages([
        Page::new("dashboard"),
        Page::simple("welcome")
            .content([
                Center::new()
                    .max_width(Width::Medium)
                    .schema([
                        SimpleHeader::new("Welcome to your workspace"),
                    ]),
            ]),
    ])
```

Simple pages use the same middleware, access checks, forms and actions as other pages. To link to a simple page from the panel navigation, call `register_navigation(true)` on it.

The title sets the browser title. Instead of `heading()` and `subheading()`, use a [simple header](../schemas/layouts#adding-a-simple-header) and its child schema to place the heading and subheading.

`Page::simple()` returns a `Page`, so you may also define it in its own module. Register [authentication pages](authentication) through `login::<User>()` and the other authentication methods instead of `pages()`.

## Submitting a form directly

Use `submit_directly(true)` on a form to send its fields only when the user submits it. Filament validates and transforms the fields, then saves the record using [model persistence](../forms/persistence) or calls `submit_using()` before redirecting to the same page with its query string:

```rust
use filament::Page;
use filament::forms::{Form, TextInput};
use serde::Deserialize;

#[derive(Deserialize)]
struct Preferences {
    project_name: String,
}

Page::new("project-preferences")
    .content([
        Form::new("preferences")
            .submit_directly(true)
            .schema([
                TextInput::new("project_name")
                    .required(true),
            ])
            .submit_using(|context, data: Preferences| async move {
                context.request().session()?.put("project_name", data.project_name);
                Ok(())
            }),
    ])
```

You may place multiple direct and ordinary forms on the same page. If validation fails, Filament returns the errors without flashing the directly submitted values to the session.

If the response is lost or the redirect fails, the submission may already have completed. Filament asks the user to check the result and blocks that form until the page reloads.

By default, Inertia sends only the first error per field after the redirect. To [show every validation message](../forms/validation#showing-every-validation-message) on a direct form, call `show_all_validation_messages(true)` on the field and return `config.all_errors(true)` from `configure()` in your `HandleInertiaRequests` middleware.

Only page forms support direct submission. Use ordinary forms in mounted surfaces such as modals.

Direct forms don't support [conflict protection](../forms/persistence#resolving-concurrent-edits), live updates, component methods or submit action arguments. Use fixed options for selects. Use an ordinary form for components with uploads and fields with item schemas, such as repeaters.

## Defining a page in its own module

To define a page in its own module, write a function that returns it, such as in `src/filament/pages/settings.rs`:

```rust
use filament::Page;
use filament::schemas::{Section, Text};

pub fn page() -> Page {
    Page::new("settings")
        .title("Site settings")
        .content([Section::new("Workspace")
            .schema([Text::new("Configure your workspace.")])])
}
```

Pass its result to `pages()`, alongside any other pages. You may chain more setters on it there:

```rust
use filament::{Page, Panel};

Panel::new("admin")
    .pages([
        crate::filament::pages::settings::page()
            .navigation_group("Settings"),
        Page::new("help"),
    ])
```

The panel reads the slug and content when the app starts, to add routes and check component keys, so keep them independent of the current request. Use [component callbacks](../forms/overview#field-callbacks) for content and visibility that depend on the request.

## Customizing the page title

The title shows in the browser tab, and is the default heading and [navigation label](navigation#customizing-the-page-navigation-label). It defaults to the slug as a headline, so `site-settings` becomes "Site Settings". To change it, use `title()`:

```rust
use filament::Page;

Page::new("settings")
    .title("Site settings")
```

Choose a title that identifies the page even if you set a different heading. When a user navigates within a panel, Filament announces the new page's title to screen readers and focuses the main content unless the page has already set focus.

## Customizing the page URL

The slug is the argument of `Page::new()`:

```rust
use filament::Page;

Page::new("site-settings")
```

## Customizing the page heading

On pages with a panel header, the heading defaults to the title. To change it, use `heading()`:

```rust
use filament::Page;

Page::new("dashboard")
    .heading("Welcome back")
```

### Adding a page subheading

To add text below the heading, use `subheading()`:

```rust
use filament::Page;

Page::new("dashboard")
    .subheading("Here is what changed since your last visit.")
```

### Using components in the heading

You may pass a schema to `heading()` or `subheading()`. When you replace the visible heading, Filament uses the page title for the browser tab and a visually hidden level-one heading:

```rust
use filament::Page;
use filament::schemas::Text;

Page::new("checkout")
    .title("Checkout")
    .heading((
        "Checkout",
        Text::new("Draft")
            .badge(true),
    ))
    .subheading(["Save your payment and delivery details separately."])
```

Use component callbacks for values that change with the request. Keep the level-one heading for Filament and use level two for sections inside the page.

## Customizing the page header

To place actions beside the heading, use `header_actions()`:

```rust
use filament::actions::Action;
use filament::Page;

Page::new("dashboard")
    .header_actions([
        Action::new("reports")
            .url("/admin/reports"),
    ])
```

To replace the breadcrumbs, heading, subheading and actions together, pass a schema to `header()`. An empty schema restores the default header. [Simple pages](#using-a-simple-page) use their own header in the content instead.

### Submitting a form from the page header

Pass the form's key to `submit_form()`. On narrow screens, header actions move below the heading. Use `Schema::end()` to keep them at the end of the row.

Both **Save address** buttons run pending field updates, validate the address and focus the first error. While the address is saving, Filament disables both buttons and leaves the payment draft untouched:

```rust
use filament::actions::Action;
use filament::forms::{Form, TextInput};
use filament::{Page, Schema};
use serde_json::Value;

Page::new("checkout")
    .header_actions(Schema::end([
        Action::new("saveAddress")
            .label("Save address")
            .submit_form("address"),
    ]))
    .content([
        Form::new("payment")
            .schema([
                TextInput::new("cardholder"),
            ])
            .submit_action_label("Save payment")
            .submit_using(|context, data: Value| async move {
                context.request().session()?.put("checkout.payment", data);
                Ok(())
            }),
        Form::new("address")
            .schema([
                TextInput::new("street")
                    .required(true),
            ])
            .submit_action_label("Save address")
            .submit_using(|context, data: Value| async move {
                context.request().session()?.put("checkout.address", data);
                Ok(())
            }),
    ])
```

To keep only the header button, use `submit_action(false)` on the form. The header accepts other components alongside actions, including [custom components](../schemas/custom-components).

## Filtering the page's data

You may add a filters form to a page, such as a dashboard, to filter the data displayed across its [stats](../schemas/stats), [charts](../schemas/charts) and other components. Pass the fields to `filters_form()`, then read the applied values in a component callback using `context.page_filters()`:

```rust
use filament::forms::DatePicker;
use filament::schemas::Stat;
use filament::{Context, Page};
use laravel::db::col;
use laravel::time::civil::Date;
use serde_json::Value;

use crate::models::Project;

Page::new("dashboard")
    .filters_form((
        DatePicker::new("startDate"),
        DatePicker::new("endDate"),
    ))
    .content([
        Stat::new("Projects", |context: Context| async move {
            let filters = context.page_filters().await?;
            let mut projects = context.new_query::<Project>()?;
            if let Some(date) = filters.get("startDate").and_then(Value::as_str) {
                projects = projects.filter(col("created_at").date().ge(date.parse::<Date>()?));
            }
            if let Some(date) = filters.get("endDate").and_then(Value::as_str) {
                projects = projects.filter(col("created_at").date().le(date.parse::<Date>()?));
            }

            Ok(projects.count().await?)
        }),
    ])
```

The form appears above the content and applies each change as the user makes it. Filament validates the filters on every request, so `page_filters()` returns only valid values, and fails with a `422` when the browser sends invalid ones. While a value is invalid, the field shows its error and the content keeps the last valid filters.

**Reset** restores each field's default value. Defaults that don't pass validation fill the form without being applied.

Filter fields don't support server searching or server callbacks that depend on draft field values. Browser expressions may depend on other filter fields.

When the filters change, Filament refreshes each component that read them, including in `visible()` or a `schema()` callback. A stat or chart infers its [key](../schemas/overview#setting-component-keys) from its label or heading when its data comes from a callback. Use `key()` if the label is dynamic, HTML or repeated, and on any other read-only component that reads the filters. A component that reads them without a key fails the page render with an error.

Filament validates the values, but you're still responsible for limiting each query to records the current user may access.

### Applying filters with a button

Use `defer_filters()` to apply the filters only when the user clicks **Apply**:

```rust
use filament::Page;

Page::new("dashboard")
    .defer_filters(true)
```

<DynamicSetting language="rust" methods="defer_filters()" expressions="none" />

### Opening the filters in a dialog

Use `filters_layout()` with `FiltersLayout::Modal` to open the filters from a button in the page header. The dialog applies the filters when the user clicks **Apply**, and **Cancel** discards their changes. `FiltersLayout::Dropdown` opens them in a dropdown from the same button:

```rust
use filament::Page;
use filament::tables::FiltersLayout;

Page::new("dashboard")
    .filters_layout(FiltersLayout::Modal)
```

Use `filters_trigger_action()` to customize the button that opens the filters. You may also use the action's [modal](../actions/modals) to change the dialog, which opens as a slide-over by default:

```rust
use filament::Page;
use filament::actions::Action;
use filament::schemas::Modal;
use filament::tables::FiltersLayout;

Page::new("dashboard")
    .filters_layout(FiltersLayout::Modal)
    .filters_trigger_action(|action: Action| {
        action
            .label("Date range")
            .modal(|modal: Modal| modal.slide_over(false))
    })
```

The page supplies the filter fields and footer actions, so you can't add custom modal content or extra footer actions here.

Use `without_filters_trigger_action()` to restore the default button and dialog presentation.

### Changing the number of filter columns

Above the content, the filters display in 2 columns on medium screens, 3 on large screens and 4 on wider screens. Dropdowns and dialogs use one column. Pass a number for `Lg` up or `(Breakpoint, usize)` pairs to `filters_form_columns()` to change this:

```rust
use filament::Page;
use filament::schemas::Breakpoint;

Page::new("dashboard")
    .filters_form_columns([(Breakpoint::Md, 2)])
```

Use `without_filters_form_columns()` to restore the defaults for the current layout.

### Persisting filters in the user's session

Filament keeps the applied filters in the user's session, separately for each page, user and [tenant](tenancy). If the form changes so that stored values no longer pass validation, Filament forgets them and applies the defaults. Use `persist_filters_in_session(false)` to start from the defaults on each visit:

```rust
use filament::Page;

Page::new("dashboard")
    .persist_filters_in_session(false)
```

<DynamicSetting language="rust" methods="persist_filters_in_session()" expressions="none" />

Filters never appear in the page URL.

## Adding a page footer

Use `footer()` to place a schema below the page content. You can use the same actions and dialogs here as in the header:

```rust
use filament::actions::Action;
use filament::{Page, Schema};

Page::new("checkout")
    .footer(Schema::end([
        Action::new("orders")
            .requires_confirmation(true)
            .url("/admin/orders"),
    ]))
```

From a custom React component, use [`openAction('footer.orders')`](../../../ui/docs/actions-and-modals#opening-an-action-by-its-key) to open this confirmation dialog.

## Customizing breadcrumbs

Resource pages show the resource's plural label followed by **List**, **Create**, **Edit** or the custom page title. [View pages](../resources/viewing-records) and [custom record pages](../resources/custom-pages#using-a-resource-record) show the record title, if configured, before their own label. Filament links the resource label to its index if the user can access it. Use `breadcrumb()` on the resource or page to change its label.

Standalone pages have no breadcrumbs by default. Set `breadcrumb()` for a single label or `breadcrumbs()` for a full trail. Use `url()` to link a breadcrumb:

```rust
use filament::{Breadcrumb, Page};

Page::new("checkout")
    .breadcrumbs([
        Breadcrumb::new("Orders")
            .url("/admin/orders"),
        Breadcrumb::new("Checkout"),
    ])
```

Use `without_breadcrumbs()` or `breadcrumbs([])` to hide the trail.

<DynamicSetting language="rust" methods="breadcrumbs()" expressions="none" />

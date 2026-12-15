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

Filament renders every page with its shared `filament/Page` frontend page, so you don't need to write a React page.

To [set the layout](../schemas/overview#setting-columns), pass a `Schema` to `content()` instead of a list, such as `Schema::new([...]).columns(2)`. Components of different types, such as a text and a [form](../forms/overview), [share a list as a tuple](../schemas/overview#sharing-a-state-path-between-fields):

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

## Defining a page in its own file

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

The title shows in the browser tab, and is the default heading and navigation label. It defaults to the slug as a headline, so `site-settings` becomes "Site Settings". To change it, use `title()`:

```rust
use filament::Page;

Page::new("settings")
    .title("Site settings")
```

## Customizing the page navigation label

To change the page's label in the navigation without changing its title, use `navigation_label()`:

```rust
use filament::Page;

Page::new("settings")
    .navigation_label("Preferences")
```

## Customizing the page URL

The slug is the argument of `Page::new()`:

```rust
use filament::Page;

Page::new("site-settings")
```

## Customizing the page heading

The heading at the top of the page defaults to the title. To change it, use `heading()`:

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

## Customizing a navigation item's icon

To show an icon beside the page's navigation label, use `navigation_icon()`. It accepts a `Heroicon` or any [icon name](../../../ui/docs/10-icons.md):

```rust
use filament::{Heroicon, Page};

Page::new("dashboard")
    .navigation_icon(Heroicon::OutlinedHome)
```

### Switching navigation item icon when it is active

To show a different icon while the page is open, use `active_navigation_icon()`:

```rust
use filament::{Heroicon, Page};

Page::new("dashboard")
    .navigation_icon(Heroicon::OutlinedHome)
    .active_navigation_icon(Heroicon::Home)
```

## Sorting navigation items

To move a page in the navigation, use `navigation_sort()`. Items sort from the lowest number, and pages without a sort count as `-1`:

```rust
use filament::Page;

Page::new("settings")
    .navigation_sort(2)
```

## Grouping navigation items

To put pages under a label in the navigation, use `navigation_group()`. Each group opens as a dropdown of its pages:

```rust
use filament::{Page, Panel};

Panel::new("admin")
    .pages([
        Page::new("dashboard"),
        Page::new("users")
            .navigation_group("Settings"),
        Page::new("billing")
            .navigation_group("Settings"),
    ])
```

Pages without a group come first. Groups follow the order of their first page, unless you [order them](#ordering-navigation-groups).

### Customizing navigation groups

You may customize navigation groups by calling `navigation_groups()` on the panel, and passing `NavigationGroup` objects in order:

```rust
use filament::navigation::NavigationGroup;
use filament::{Heroicon, Panel};

Panel::new("admin")
    .navigation_groups([
        NavigationGroup::new("Shop")
            .icon(Heroicon::OutlinedShoppingCart),
        NavigationGroup::new("Blog")
            .icon(Heroicon::OutlinedPencil),
        NavigationGroup::new("Settings")
            .icon(Heroicon::OutlinedCog6Tooth),
    ])
```

In this example, we pass in a custom `icon()` for the groups. A page's `navigation_group()` matches a group by its label.

#### Ordering navigation groups

By using `navigation_groups()`, you are defining a new order for the navigation groups. If you just want to reorder the groups and not define an entire `NavigationGroup` object, you may just pass the labels of the groups in the new order:

```rust
use filament::Panel;

Panel::new("admin")
    .navigation_groups(["Shop", "Blog", "Settings"])
```

Groups you don't register come after the registered ones, in the order of their first page.

### Registering navigation groups with an enum

You can use an enum to register navigation groups, which allows you to control their labels, icons and order in a single place. Convert it into `NavigationGroup`, and pass its variants to `navigation_groups()` in order:

```rust
use filament::navigation::NavigationGroup;
use filament::{Heroicon, Panel};

enum Group {
    Shop,
    Settings,
}

impl From<Group> for NavigationGroup {
    fn from(group: Group) -> Self {
        match group {
            Group::Shop => NavigationGroup::new("Shop").icon(Heroicon::OutlinedShoppingCart),
            Group::Settings => NavigationGroup::new("Settings").icon(Heroicon::OutlinedCog6Tooth),
        }
    }
}

Panel::new("admin")
    .navigation_groups([Group::Shop, Group::Settings])
```

## Disabling page navigation items

To leave a page out of the navigation, use `register_navigation(false)`. It's still served at its URL, so protect it with [middleware](overview#protecting-a-panel) if needed:

```rust
use filament::Page;

Page::new("audit-log")
    .register_navigation(false)
```

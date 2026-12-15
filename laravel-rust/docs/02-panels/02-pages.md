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

You do not need to create a React page for each Rust page. Filament renders the content using its shared `filament/Page` frontend page.

`content()` accepts a list, which uses the default one-column layout, or a `Schema`, such as `Schema::new([...]).columns(2)`. See [configuring the layout](../schemas/overview#setting-columns). Components of different types, such as a text and a [form](../forms/overview), need `Component::from()` or `.into()` to [share one list](../schemas/overview#sharing-a-state-path-between-fields):

```rust
use filament::Page;
use filament::forms::{Form, TextInput};
use filament::schemas::{Component, Text};

Page::new("settings")
    .content([
        Component::from(Text::new("These settings apply to the whole site.")),
        Component::from(
            Form::new("settings")
                .schema([TextInput::new("site_name")]),
        ),
    ])
```

The page has no component key or methods. Its content is the root for its components' [keys](../schemas/overview#setting-component-keys).

## Defining a page in its own file

Define a page in its own module with a function that returns it, such as `src/filament/pages/settings.rs`:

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

Pass its result to `pages()`. You can still chain setters on it there, such as to place it in the navigation:

```rust
use filament::{Page, Panel};

Panel::new("admin")
    .pages([
        crate::filament::pages::settings::page()
            .navigation_group("Settings"),
        Page::new("help"),
    ])
```

The panel builds the page once, when the app starts, and checks its component keys then. Keep its content independent of the current request, and use [component callbacks](../forms/overview#field-callbacks) for request-dependent content and visibility.

## Customizing the page title

By default, the title is the slug as a headline: `site-settings` becomes "Site Settings". Use `title()` to change it:

```rust
use filament::Page;

Page::new("settings")
    .title("Site settings")
```

The title is shown in the browser tab, and is the default heading and navigation label.

## Customizing the page navigation label

Use `navigation_label()` to change the page's label in the navigation without changing its title:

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

The heading at the top of the page is the title by default. Use `heading()` to change it:

```rust
use filament::Page;

Page::new("dashboard")
    .heading("Welcome back")
```

### Adding a page subheading

Use `subheading()` to add text below the heading:

```rust
use filament::Page;

Page::new("dashboard")
    .subheading("Here is what changed since your last visit.")
```

## Customizing a navigation item's icon

Use `navigation_icon()` to show an icon beside the page's navigation label. It accepts a `Heroicon` or any [icon name](../../../ui/docs/10-icons.md):

```rust
use filament::{Heroicon, Page};

Page::new("dashboard")
    .navigation_icon(Heroicon::OutlinedHome)
```

### Switching navigation item icon when it is active

Use `active_navigation_icon()` to show a different icon while the page is open:

```rust
use filament::{Heroicon, Page};

Page::new("dashboard")
    .navigation_icon(Heroicon::OutlinedHome)
    .active_navigation_icon(Heroicon::Home)
```

## Sorting navigation items

Navigation items follow the order of `pages()`. Use `navigation_sort()` to move a page. Items sort from the lowest number, and pages without a sort count as `-1`:

```rust
use filament::Page;

Page::new("settings")
    .navigation_sort(2)
```

## Grouping navigation items

Use `navigation_group()` to put pages under a label in the navigation. Each group opens as a dropdown of its pages:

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

In this example, we pass in a custom `icon()` for the groups. A page's `navigation_group()` matches a group by its label. Each `navigation_groups()` call adds its groups after those of earlier calls.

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

Use `register_navigation(false)` to leave a page out of the navigation. It's still served at its URL, so protect it with [middleware](overview#protecting-a-panel) if needed:

```rust
use filament::Page;

Page::new("audit-log")
    .register_navigation(false)
```

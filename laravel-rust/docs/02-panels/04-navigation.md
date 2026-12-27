---
title: Navigation
---

## Introduction

Filament adds [pages](pages) to the panel's navigation using their titles as labels. [Simple pages](pages#using-a-simple-page) are hidden by default.

## Customizing the page navigation label

To change the page's label in the navigation without changing its title, use `navigation_label()`:

```rust
use filament::Page;

Page::new("settings")
    .navigation_label("Preferences")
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

---
title: Navigation
---

## Introduction

Filament adds [pages](pages) to the panel's navigation using their titles as labels. [Simple pages](pages#using-a-simple-page) are hidden by default.

By default, Filament displays a sidebar on desktop. On small screens, the menu button opens the navigation in a drawer.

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

## Adding a badge to a navigation item

Use `navigation_badge()` to display text or a count beside a page. Pass `"0"` to show zero, or use `without_navigation_badge()` to remove the badge.

The following query uses Filament's `database` feature:

```rust
use filament::{Color, Context, Page};
use laravel::OrAbort;

use crate::models::{Project, User};

async fn outstanding_calls(context: Context) -> laravel::Result<String> {
    let user = context.request().user::<User>().await?.or_abort(401)?;
    let count = context.new_query::<Project>()?
        .filter(Project::organization_id.eq(user.organization_id))
        .filter(Project::needs_call.eq(true))
        .count()
        .await?;

    Ok(count.to_string())
}

Page::new("projects")
    .navigation_badge(outstanding_calls)
    .navigation_badge_color(Color::Warning)
    .navigation_badge_tooltip("Outstanding calls")
```

Filament calculates the badge when it builds the navigation. Blank text hides the badge.

<DynamicSetting language="rust" methods="navigation_badge() navigation_badge_color() navigation_badge_tooltip()" expressions="none" />

### Refreshing badges when records change

Use `realtime_navigation_badges()` to rebuild the navigation after a committed change to a resource's model. [Observe the model](../schemas/realtime#observing-model-changes) and pass the slug of each resource whose changes affect a badge:

```rust
use filament::Panel;

Panel::new("admin")
    .realtime_navigation_badges(["orders"])
```

Filament recalculates the badges for each viewer. A viewer who can't view a resource's list doesn't receive its changes.

Each resource needs a model and a table, not a [data source](../resources/data-sources), and follows the [live list](../tables/overview#refreshing-live-lists) requirements, including a direct relationship to the tenant on tenant panels.

## Sorting navigation items

To move a page in the navigation, use `navigation_sort()`. Items sort from the lowest number, and pages without a sort count as `-1`:

```rust
use filament::Page;

Page::new("settings")
    .navigation_sort(2)
```

## Grouping navigation items

To put pages under a label in the navigation, use `navigation_group()`:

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

Items without a group come first. Groups follow the order of their first item, unless you [order them](#ordering-navigation-groups). Empty groups don't appear.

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

Groups you don't register come after the registered ones, in the order of their first item.

#### Collapsing navigation groups

Users can collapse sidebar groups by default. To start a group collapsed, use `collapsed(true)`. To keep a group open, use `collapsible(false)`:

```rust
use filament::navigation::NavigationGroup;
use filament::Panel;

Panel::new("admin")
    .navigation_groups([
        NavigationGroup::new("Shop")
            .collapsible(false),
        NavigationGroup::new("Settings")
            .collapsed(true),
    ])
```

Filament remembers group choices in the browser for each panel. In the expanded sidebar and mobile drawer, the group containing the current page stays open.

<DynamicSetting language="rust" methods="collapsed() collapsible()" expressions="none" />

To keep groups open by default, use `collapsible_navigation_groups(false)`:

```rust
use filament::Panel;

Panel::new("admin")
    .collapsible_navigation_groups(false)
```

`collapsed()` also sets `collapsible()` to the same value. Call `without_collapsible()` to inherit the panel setting again.

<DynamicSetting language="rust" methods="collapsible_navigation_groups()" expressions="none" />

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
            Group::Shop => NavigationGroup::new("Shop")
                .icon(Heroicon::OutlinedShoppingCart)
                .collapsible(false),
            Group::Settings => NavigationGroup::new("Settings")
                .icon(Heroicon::OutlinedCog6Tooth)
                .collapsed(true),
        }
    }
}

Panel::new("admin")
    .navigation_groups([Group::Shop, Group::Settings])
```

## Collapsing the sidebar on desktop

To let users collapse the sidebar to icons, use `sidebar_collapsible_on_desktop(true)`. Filament remembers the choice in the browser for each panel:

```rust
use filament::Panel;

Panel::new("admin")
    .sidebar_collapsible_on_desktop(true)
```

The collapsed sidebar shows each item's icon, or its initials if it has no icon. If you set an [icon on a group](#customizing-navigation-groups), the group icon opens a dropdown of its items instead. Item icons appear in the dropdown rather than the expanded group.

To let users hide the entire sidebar instead, use `sidebar_fully_collapsible_on_desktop(true)`:

```rust
use filament::Panel;

Panel::new("admin")
    .sidebar_fully_collapsible_on_desktop(true)
```

If both options are enabled, the icons remain visible. You may change the sidebar widths in your [theme](../../../ui/docs/08-themes.md#setting-density-shape-and-elevation).

<DynamicSetting language="rust" methods="sidebar_collapsible_on_desktop() sidebar_fully_collapsible_on_desktop()" expressions="none" />

## Using top navigation

To display navigation in the topbar instead of the sidebar on desktop, use `top_navigation(true)`. Each group opens as a dropdown:

```rust
use filament::Panel;

Panel::new("app")
    .top_navigation(true)
```

<DynamicSetting language="rust" methods="top_navigation()" expressions="none" />

## Setting the sub-navigation position

[Resource record pages](../resources/overview#resource-sub-navigation) show their sub-navigation at the start of the page by default. To change the position for every page in the panel, use `sub_navigation_position()`. Use `SubNavigationPosition::End`, or `SubNavigationPosition::Top` to show it as tabs above the content:

```rust
use filament::Panel;
use filament::pages::SubNavigationPosition;

Panel::new("admin")
    .sub_navigation_position(SubNavigationPosition::End)
```

<DynamicSetting language="rust" methods="sub_navigation_position()" expressions="none" />

## Registering custom navigation items

Use `navigation_items()` to add relative, HTTP(S), `mailto:` or `tel:` links alongside your pages. Custom links open in the browser and come before pages with the same sort:

```rust
use filament::navigation::NavigationItem;
use filament::{Color, Context, Heroicon, Panel};

use crate::models::User;

Panel::new("admin")
    .navigation_items([
        NavigationItem::new("Help")
            .url("https://example.org/help")
            .open_url_in_new_tab(true)
            .icon(Heroicon::OutlinedQuestionMarkCircle)
            .group("Support")
            .sort(2)
            .badge("New")
            .badge_color(Color::Success)
            .badge_tooltip("Updated help center")
            .visible(|context: Context| async move {
                Ok(context.request().user::<User>().await?.is_some_and(|user| user.editor))
            })
            .extra_attributes([("data-track", "help")]),
    ])
```

Use `hidden()` to hide a link even when `visible()` returns `true`. Use `open_url_in_new_tab(false)` to open the link in the current tab again.

Calling `badge()` again resets the color. Use `without_badge()` to remove the badge. The `badge_color()` and `badge_tooltip()` callbacks may take the badge text as a `String` after the `Context`.

<DynamicSetting language="rust" methods="label() url() open_url_in_new_tab() icon() active_icon() group() sort() badge() badge_color() badge_tooltip() visible() hidden() extra_attributes()" expressions="none" />

### Highlighting a custom navigation item

Use `active_when()` to mark a custom link as current. If the link points to a restricted page, set `visible()` separately to hide it from users who can't open that page:

```rust
use filament::Context;
use filament::navigation::NavigationItem;

NavigationItem::new("Reports")
    .url("/admin/reports")
    .active_when(|context: Context| async move {
        let path = context.request().path();
        Ok(path == "/admin/reports" || path.starts_with("/admin/reports/"))
    })
```

## Nesting navigation items

Use `navigation_parent_item()` to place a page under another item in the same group. You may use the parent's label, page slug or custom `key()`:

```rust
use filament::navigation::NavigationItem;
use filament::{Page, Panel};

Panel::new("admin")
    .navigation_items([
        NavigationItem::new("Sales")
            .key("sales"),
        NavigationItem::new("Export")
            .parent_item("sales")
            .url("/export"),
    ])
    .pages([
        Page::new("orders")
            .navigation_parent_item("sales"),
    ])
```

You can also pass an array of `NavigationItem` objects to `child_items()` on a parent. Filament sorts both sets of children together and supports one level of nesting.

Opening a child highlights its parent. A parent without a URL opens its children. If the parent is missing or hidden, Filament omits its children from the navigation.

<DynamicSetting language="rust" methods="navigation_parent_item() parent_item() key()" expressions="none" />

## Disabling page navigation items

Use `register_navigation(false)` to leave a page out of the navigation. **Hiding a link doesn't restrict access to the page.**

```rust
use filament::Page;

Page::new("audit-log")
    .register_navigation(false)
```

<DynamicSetting language="rust" methods="register_navigation()" expressions="none" />

## Authorizing access to a page

Use `authorize_access()` to restrict a page to users who have permission to open it. Filament checks access before showing the generated navigation item and on every page request, component call and form submission:

```rust
use filament::{Context, Page};
use laravel::auth::Access;

use crate::models::User;

Page::new("reports")
    .authorize_access(|context: Context| async move {
        let user = context.request().user::<User>().await?;

        Ok(Access::from(user.is_some_and(|user| user.can_view_orders)))
    })
```

Pass `Access::deny_as_not_found()` to return a 404, or use `without_authorize_access()` to remove the page restriction. [Panel access](overview#protecting-a-panel) and resource access still apply.

Use `page.access_authorization_response(&context).await?` for the full decision or `page.can_access(&context).await?` for a boolean.

<DynamicSetting language="rust" methods="authorize_access()" expressions="none" />

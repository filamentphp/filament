---
title: Tabs
---

## Introduction

You may split a schema into tabs to show one group of components at a time:

```rust
use filament::forms::TextInput;
use filament::schemas::{Tab, Tabs};

Tabs::new("Settings")
    .tabs([
        Tab::new("Profile")
            .schema([
                TextInput::new("name"),
            ]),
        Tab::new("Billing")
            .schema([
                TextInput::new("billing_email")
                    .email(),
            ]),
    ])
```

Switching tabs keeps field values and validation messages. Filament opens the tab containing the first error it reveals. Disabling the fields in a tab leaves its header usable.

Filament uses the group's label to name the tab list for screen readers. Use `hidden_label(true)` on an individual tab to hide its label visually. Use `Tabs::default()` or `Tab::default()` to omit the label.

Filament derives keys from fixed plain-text labels, such as `billing::tab` for `Billing`. Set a unique `key()` when Filament can't derive one or when keys repeat within a group.

<DynamicSetting language="rust" methods="tabs()" expressions="none" />

<DynamicSetting language="rust" methods="label() hidden_label()" expressions="browser" />

Use tabs for panels on the same page. Use links for navigation to other pages and list tabs for filtering records.

## Navigating tabs using the keyboard

Use the arrow keys to move between tabs, then Enter or Space to open one. Home and End move to the first and last tabs. To open a tab as soon as it receives focus, use `activate_tab_on_focus()`:

```rust
use filament::schemas::Tabs;

Tabs::new("Settings")
    .activate_tab_on_focus(true)
```

<DynamicSetting language="rust" methods="activate_tab_on_focus()" expressions="browser" />

## Setting the default active tab

The first tab opens by default. Pass the position of another tab to `active_tab()`, counting from 1:

```rust
use filament::schemas::Tabs;

Tabs::new("Settings")
    .active_tab(2)
```

<DynamicSetting language="rust" methods="active_tab()" expressions="browser" />

## Setting a tab icon

Use `icon()` to put an icon before the label. To put it after the label instead, use `icon_position()`:

```rust
use filament::schemas::Tab;
use filament::{Heroicon, IconPosition};

Tab::new("Billing")
    .icon(Heroicon::CreditCard)
    .icon_position(IconPosition::After)
```

<DynamicSetting language="rust" methods="icon() icon_position()" expressions="browser" />

## Setting a tab badge

Use `badge()` to show text or a number beside the label. The badge uses the primary color by default:

```rust
use filament::Color;
use filament::schemas::Tab;

Tab::new("Invoices")
    .badge(3)
    .badge_color(Color::Warning)
    .badge_tooltip("Overdue invoices")
```

Use `badge_icon()` and `badge_icon_position()` to add an icon to the badge. The badge's color, icon, icon position and tooltip callbacks can take the resolved value as `badge: Option<String>` after `context: Context`.

<DynamicSetting language="rust" methods="badge() badge_color() badge_icon() badge_icon_position() badge_tooltip()" expressions="browser" />

### Lazy loading tab badges

Use `lazy_loaded_badge()` to calculate a badge in a separate request when the tab bar enters the viewport. Put the expensive work inside the callback:

```rust
use filament::Context;
use filament::schemas::Tab;

use crate::models::Project;

Tab::new("Projects")
    .badge(|context: Context| async move {
        let count = context.new_query::<Project>()?
            .filter(Project::needs_call.eq(true))
            .count()
            .await?;

        Ok(count.into())
    })
    .lazy_loaded_badge(true)
```

<DynamicSetting language="rust" methods="lazy_loaded_badge()" expressions="none" />

## Lazy loading tab content

Pass a `Schema` with `lazy_loaded()` to defer a tab's content until it opens and comes into view. Fields still participate in validation and submission before the tab opens:

```rust
use filament::Schema;
use filament::forms::TextInput;
use filament::schemas::Tab;

Tab::new("Billing")
    .schema(
        Schema::new([
            TextInput::new("billing_email")
                .required(true),
        ])
            .lazy_loaded(true),
    )
```

Forms using `submit_directly()` don't support [lazy loading](overview#lazy-loading-a-child-schema).

## Using grid columns within a tab

Use `columns()` on the tab to arrange its content in a [grid](layouts):

```rust
use filament::forms::TextInput;
use filament::schemas::Tab;

Tab::new("Profile")
    .schema([
        TextInput::new("first_name"),
        TextInput::new("last_name"),
    ])
    .columns(2)
```

## Disabling scrollable tabs

Horizontal tabs scroll when they don't fit. Use `scrollable(false)` to move the extra tabs into a menu and keep the selected tab visible:

```rust
use filament::schemas::Tabs;

Tabs::new("Settings")
    .scrollable(false)
```

<DynamicSetting language="rust" methods="scrollable()" expressions="browser" />

Use Tab to reach the **More tabs** menu. The arrow keys move between the tabs outside the menu.

## Using vertical tabs

Use `vertical()` to place the tabs beside the content:

```rust
use filament::schemas::Tabs;

Tabs::new("Settings")
    .vertical(true)
```

<DynamicSetting language="rust" methods="vertical()" expressions="browser" />

## Removing the styled container

Use `contained(false)` to remove the card around the tabs:

```rust
use filament::schemas::Tabs;

Tabs::new("Settings")
    .contained(false)
```

<DynamicSetting language="rust" methods="contained()" expressions="browser" />

## Persisting the current tab in the browser

Use `persist_tab()` with a unique `id()` to remember the selected tab in local storage:

```rust
use filament::schemas::Tabs;

Tabs::new("Settings")
    .id("account-settings")
    .persist_tab(true)
```

<DynamicSetting language="rust" methods="persist_tab()" expressions="browser" />

## Persisting the current tab in the URL's query string

Use `persist_tab_in_query_string()` to store the selected tab's key in the `tab` query parameter. Use `persist_tab_in_query_string_key()` to choose a different parameter name if the page has more than one group:

```rust
use filament::schemas::{Tab, Tabs};

Tabs::new("Settings")
    .tabs([
        Tab::new("Profile")
            .key("profile"),
        Tab::new("Billing")
            .key("billing"),
    ])
    .persist_tab_in_query_string_key("settings")
```

Opening `?settings=billing` selects Billing even if the browser remembers a different tab. Use `without_tab_in_query_string()` to disable query string persistence.

By default, selecting a tab replaces the current browser history entry. Call `persist_tab_in_query_string_history(true)` after `persist_tab_in_query_string()` or `persist_tab_in_query_string_key()` to let users move between tabs with Back and Forward.

<DynamicSetting language="rust" methods="persist_tab_in_query_string_key()" expressions="browser" />

---
title: Empty states
---

## Introduction

Use an empty state to explain why there's no content to show and what the user can do next. An empty state requires a heading and may have a description, an [icon](#adding-an-icon-to-the-empty-state) and a [footer](#inserting-actions-and-other-components-in-the-footer-of-an-empty-state):

```rust
use filament::schemas::EmptyState;

EmptyState::new("No projects yet")
    .description("Create your first project to start organizing tasks.")
```

You can replace the heading using `heading()`. The heading and description accept plain text or [filtered HTML](primes#rendering-html).

<DynamicSetting language="rust" methods="new() heading() description()" expressions="browser" />

## Adding an icon to the empty state

Use `icon()` to display an icon above the heading. The icon uses the primary color by default. You can change its color using `icon_color()` and set `icon_size()` to `IconSize::Small`, `IconSize::Medium` or `IconSize::Large` (the default):

```rust
use filament::schemas::EmptyState;
use filament::{Color, Heroicon, IconSize};

EmptyState::new("No projects yet")
    .icon(Heroicon::OutlinedFolderOpen)
    .icon_color(Color::Indigo)
    .icon_size(IconSize::Medium)
```

<DynamicSetting language="rust" methods="icon() icon_color() icon_size()" expressions="browser" />

## Inserting actions and other components in the footer of an empty state

An empty state accepts child components only in its footer. Pass [actions](../actions/overview), text or other components to `footer()`, or pass a `Schema` to control their layout:

```rust
use filament::Heroicon;
use filament::actions::Action;
use filament::schemas::EmptyState;

EmptyState::new("No projects yet")
    .footer([
        Action::new("createProject")
            .icon(Heroicon::Plus)
            .url("/admin/projects/create"),
    ])
```

Actions in the footer use the same authorization checks as other actions. Use `without_footer()` to remove the footer.

The footer adds a level to the keys and state paths of its fields, so a field named `note` has the state path `footer.note`. Give empty states distinct keys when they share a parent.

<DynamicSetting language="rust" methods="footer()" expressions="none" />

## Making the empty state compact

Use `compact(true)` to reduce the padding and place the icon beside the text:

```rust
use filament::Heroicon;
use filament::schemas::EmptyState;

EmptyState::new("No files attached")
    .icon(Heroicon::OutlinedPhoto)
    .compact(true)
```

<DynamicSetting language="rust" methods="compact()" expressions="browser" />

## Removing the empty state container

Use `contained(false)` to remove the background, border and shadow, for example when the empty state is inside a section:

```rust
use filament::schemas::EmptyState;

EmptyState::new("No recent activity")
    .contained(false)
```

<DynamicSetting language="rust" methods="contained()" expressions="browser" />

## Changing the heading level

The heading inherits the [schema's heading level](layouts#setting-the-starting-heading-level). Use `heading_level()` to override it without changing the appearance:

```rust
use filament::schemas::{EmptyState, HeadingLevel};

EmptyState::new("No recent activity")
    .heading_level(HeadingLevel::H3)
```

<DynamicSetting language="rust" methods="heading_level()" expressions="browser" />

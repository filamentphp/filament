---
title: Callouts
---

## Introduction

Use a callout to draw attention to instructions or feedback next to the content they concern:

```rust
use filament::schemas::Callout;

Callout::new("Scheduled maintenance")
    .description("Save your work before the update starts at 10 PM.")
    .info()
```

The heading and description accept plain text or [filtered HTML](primes#rendering-html). You can replace the heading using `heading()`, or leave it out with `Callout::new("")`.

<DynamicSetting language="rust" methods="new() heading() description()" expressions="browser" />

## Using status variants

Use `danger()`, `info()`, `success()` or `warning()` to set the icon, icon color, background color and screen reader label for that status:

```rust
use filament::schemas::Callout;

Callout::new("Payment successful")
    .description("Your order has been confirmed and is being processed.")
    .success()
```

You can also pass the status name to `status()`. A status without a built-in variant sets only the colors.

<DynamicSetting language="rust" methods="status()" expressions="browser" />

## Removing the background color

Status callouts have a colored background. Use `without_color()` to remove it while keeping the status icon and icon color:

```rust
use filament::schemas::Callout;

Callout::new("Storage almost full")
    .description("You have 2 GB remaining on your plan.")
    .warning()
    .without_color()
```

## Adding a custom icon

Use `icon()` to add an icon or replace the status icon:

```rust
use filament::Heroicon;
use filament::schemas::Callout;

Callout::new("Pro tip")
    .description("Press ? to see all keyboard shortcuts.")
    .icon(Heroicon::OutlinedLightBulb)
```

<DynamicSetting language="rust" methods="icon()" expressions="browser" />

### Changing the icon color

The icon uses the status color or, without a status, the callout color. Use `icon_color()` to change it:

```rust
use filament::schemas::Callout;
use filament::{Color, Heroicon};

Callout::new("Pro tip")
    .description("Press ? to see all keyboard shortcuts.")
    .icon(Heroicon::OutlinedLightBulb)
    .icon_color(Color::Primary)
```

<DynamicSetting language="rust" methods="icon_color()" expressions="browser" />

### Changing the icon size

The icon is large by default. Use `icon_size()` to set it to `IconSize::Small` or `IconSize::Medium`:

```rust
use filament::IconSize;
use filament::schemas::Callout;

Callout::new("Quick note")
    .description("This callout has a smaller icon.")
    .info()
    .icon_size(IconSize::Small)
```

<DynamicSetting language="rust" methods="icon_size()" expressions="browser" />

## Using a custom background color

Use `color()` to set the background color:

```rust
use filament::schemas::Callout;
use filament::{Color, Heroicon};

Callout::new("Pro tip")
    .description("Press ? to see all keyboard shortcuts.")
    .color(Color::Primary)
    .icon(Heroicon::OutlinedLightBulb)
```

<DynamicSetting language="rust" methods="color()" expressions="browser" />

## Adding actions to the callout footer

Use `actions()` to add [actions](../actions/overview) below the text. They default to small links, and each call adds to the actions already registered:

```rust
use filament::actions::Action;
use filament::schemas::Callout;

Callout::new("Your trial ends in 3 days")
    .description("Upgrade now to keep access to all premium features.")
    .warning()
    .actions([
        Action::new("upgrade")
            .label("Upgrade to Pro")
            .button()
            .url("/admin/billing"),
        Action::new("comparePlans")
            .url("/admin/plans"),
    ])
```

Actions in a callout use the same authorization checks as other actions. `footer_actions()` is an alias of `actions()`.

You can pass a closure that returns the actions for the current request.

<DynamicSetting language="rust" methods="actions() footer_actions()" expressions="none" />

### Changing the footer actions alignment

Footer actions are aligned to the start. Use `footer_actions_alignment()` to set `Alignment::Center`, `Alignment::End` or `Alignment::Between`:

```rust
use filament::Alignment;
use filament::actions::Action;
use filament::schemas::Callout;

Callout::new("Updates available")
    .description("New features and improvements are ready to install.")
    .info()
    .actions([Action::new("install")
        .url("/admin/updates")])
    .footer_actions_alignment(Alignment::End)
```

<DynamicSetting language="rust" methods="footer_actions_alignment()" expressions="server" />

## Adding custom footer content

Use `footer()` to replace the footer actions with text, components or a `Schema` with its own alignment:

```rust
use filament::Schema;
use filament::actions::Action;
use filament::schemas::Callout;

Callout::new("Backup complete")
    .description("Your data has been backed up to the cloud.")
    .success()
    .footer(Schema::between((
        "Last backup: 5 minutes ago",
        Action::new("viewBackups")
            .url("/admin/backups"),
    )))
```

The footer adds a level to the keys and state paths of its fields, so a field named `note` has the state path `footer.note`. Give sibling callouts distinct keys. Use `without_footer()` to remove the footer, including its actions.

<DynamicSetting language="rust" methods="footer()" expressions="none" />

## Adding custom control content

Use `controls()` to put text, components or a `Schema` in the top corner, replacing any control actions:

```rust
use filament::schemas::Callout;

Callout::new("Storage almost full")
    .warning()
    .controls("2 GB left")
```

Like the footer, the controls add `controls` to the keys and state paths of their fields. Use `without_controls()` to remove them, including their actions.

<DynamicSetting language="rust" methods="controls()" expressions="none" />

## Adding control actions to the callout

Use `control_actions()` to add actions to the top corner. They default to small buttons, and each call adds to the actions already registered:

```rust
use filament::Heroicon;
use filament::actions::Action;
use filament::schemas::Callout;

Callout::new("Your trial ends tomorrow")
    .warning()
    .control_actions([Action::new("help")
        .icon(Heroicon::QuestionMarkCircle)
        .icon_button()
        .url("/help/billing")])
```

You can pass a closure that returns the actions for the current request.

<DynamicSetting language="rust" methods="control_actions()" expressions="none" />

## Changing the heading level

The heading inherits the [schema's heading level](layouts#setting-the-starting-heading-level). Use `heading_level()` to override it without changing the appearance:

```rust
use filament::schemas::{Callout, HeadingLevel};

Callout::new("Billing details are missing")
    .warning()
    .heading_level(HeadingLevel::H3)
```

<DynamicSetting language="rust" methods="heading_level()" expressions="browser" />

## Announcing dynamically revealed callouts

Status variants don't make a callout a live region. When an action reveals a callout, use `role="status"` to announce it politely, or `role="alert"` for an urgent message:

```rust
use filament::schemas::Callout;

Callout::new("Changes saved")
    .success()
    .extra_attributes([("role", "status")])
```

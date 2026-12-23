---
title: Callouts
---

## Introduction

Use a callout to highlight information next to the content it concerns:

```rust
use filament::schemas::Callout;

Callout::new("Scheduled maintenance")
    .description("Save your work before the update starts at 10 PM.")
    .info()
```

The heading and description accept plain text or [filtered HTML](primes#rendering-html). You can replace the heading with `heading()` or omit it with `Callout::new("")`.

<DynamicSetting language="rust" methods="new() heading() description()" expressions="browser" />

## Using status variants

Use `info()`, `success()`, `warning()` or `danger()` to set a default color, icon and screen reader label. You can also pass the status name to `status()`.

To keep the status but remove the background tint, use `without_color()`:

```rust
use filament::schemas::Callout;

Callout::new("Storage almost full")
    .warning()
    .without_color()
```

<DynamicSetting language="rust" methods="status()" expressions="browser" />

## Customizing the color and icon

Use `color()` to set the background and `icon()` to replace the default icon. The icon uses the status color or, without a status, the callout color. You can override it with `icon_color()` and set `icon_size()` to `IconSize::Small`, `IconSize::Medium` or `IconSize::Large` (the default):

```rust
use filament::schemas::Callout;
use filament::{Color, Heroicon, IconSize};

Callout::new("Press ? to see all keyboard shortcuts")
    .color(Color::Indigo)
    .icon(Heroicon::OutlinedLightBulb)
    .icon_color(Color::Primary)
    .icon_size(IconSize::Medium)
```

<DynamicSetting language="rust" methods="color() icon() icon_color() icon_size()" expressions="browser" />

## Adding footer and control actions

Use `actions()` or `footer_actions()` to add [actions](../actions/overview) below the text. Use `control_actions()` to add actions in the top corner. Each call appends actions to the ones already registered:

```rust
use filament::actions::Action;
use filament::schemas::Callout;
use filament::{Alignment, Heroicon};

Callout::new("Your trial ends tomorrow")
    .warning()
    .actions([
        Action::new("comparePlans")
            .url("/plans"),
    ])
    .footer_actions_alignment(Alignment::End)
    .control_actions([
        Action::new("help")
            .icon(Heroicon::QuestionMarkCircle)
            .icon_button()
            .url("/help/billing"),
    ])
```

Footer actions default to small links aligned to the start. Control actions default to small buttons. Both use the same authorization checks as any other action.

<DynamicSetting language="rust" methods="actions() footer_actions() control_actions()" expressions="none" />
<DynamicSetting language="rust" methods="footer_actions_alignment()" expressions="server" />

## Adding custom footer and control content

Use `footer()` or `controls()` to replace the corresponding actions with text, components or a `Schema` with its own alignment:

```rust
use filament::actions::Action;
use filament::schemas::Callout;
use filament::Schema;

Callout::new("Backup complete")
    .success()
    .footer(Schema::between((
        "Saved at 10:30 AM",
        Action::new("viewBackups")
            .url("/admin/backups"),
    )))
    .controls("2 GB")
```

Each slot adds `footer` or `controls` to child keys and state paths. Give sibling callouts with slots distinct keys. Use `without_footer()` or `without_controls()` to remove a slot.

<DynamicSetting language="rust" methods="footer() controls()" expressions="none" />

## Announcing dynamically revealed callouts

Status variants don't make static instructions a live region. When an action reveals feedback, use `role="status"` to announce it politely, or `role="alert"` for an urgent message:

```rust
use filament::schemas::Callout;

Callout::new("Changes saved")
    .success()
    .extra_attributes([("role", "status")])
```

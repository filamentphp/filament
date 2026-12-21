---
title: Toggle
---

## Introduction

A toggle is an on/off switch for a boolean value. It starts off, and submits `true` when on and `false` when off:

```rust
use filament::forms::Toggle;

Toggle::new("is_admin")
```

Use a `bool` in your submission type:

```rust
use serde::Deserialize;

#[derive(Deserialize)]
struct Settings {
    is_admin: bool,
}
```

When filling the form, blank values, `false`, `0` and `"0"` leave the toggle off. Other values, including the string `"false"`, turn it on.

See [forms](overview) for filling, submitting, visibility, labels and callbacks.

## Setting a default value

You may turn the toggle on with `default(true)` when the form has no value for the field:

```rust
use filament::forms::Toggle;

Toggle::new("is_subscribed")
    .default(true)
```

<DynamicSetting language="rust" methods="default()" expressions="server" />

## Adding icons to the toggle button

You may show an icon in the switch while it's on with `on_icon()`, and while it's off with `off_icon()`:

```rust
use filament::Heroicon;
use filament::forms::Toggle;

Toggle::new("is_admin")
    .on_icon(Heroicon::Bolt)
    .off_icon(Heroicon::User)
```

<DynamicSetting language="rust" methods="on_icon() off_icon()" expressions="browser" />

The icons are decorative. The switch's position shows whether it's on, and screen readers announce it.

## Customizing the color of the toggle button

The switch is `Color::Primary` while on and a light neutral while off. You may change the colors with `on_color()` and `off_color()`. Setting `off_color(Color::Gray)` gives the off switch a darker gray than the default:

```rust
use filament::Color;
use filament::forms::Toggle;

Toggle::new("is_admin")
    .on_color(Color::Success)
    .off_color(Color::Danger)
```

<DynamicSetting language="rust" methods="on_color() off_color()" expressions="browser" />

## Positioning the label above

By default, the label sits beside the switch. You may place it above the switch with `inline(false)`:

```rust
use filament::forms::Toggle;

Toggle::new("is_admin")
    .inline(false)
```

[`inline_label()`](overview#displaying-a-fields-label-inline) takes precedence over `inline()`.

<DynamicSetting language="rust" methods="inline()" expressions="browser" />

## Toggle validation

A toggle that's off has a value, `false`, so [`required(true)`](validation) accepts it. Use `accepted(true)` to require `true` or `declined(true)` to require `false`.

### Accepted validation

You may require the toggle to be on with the `accepted()` method:

```rust
use filament::forms::Toggle;

Toggle::new("terms_of_service")
    .accepted(true)
```

You may pass a condition to apply the rule only to business accounts:

```rust
use filament::expression::state;
use filament::forms::Toggle;

Toggle::new("terms_of_service")
    .accepted(state("is_business").is_true())
```

<DynamicSetting language="rust" methods="accepted()" expressions="server" />

### Declined validation

You may require the toggle to be off with `declined(true)`. Like `accepted()`, it takes a condition:

```rust
use filament::forms::Toggle;

Toggle::new("is_under_18")
    .declined(true)
```

<DynamicSetting language="rust" methods="declined()" expressions="server" />

## Allowing one toggle on in a repeater

Inside a [repeater](repeater), `fix_indistinct_state(true)` turns the toggle off in the other items when the user turns it on in one. It also makes the toggle [`distinct()`](repeater#distinct-state-validation) and `live(true)`:

```rust
use filament::forms::{Repeater, Toggle};

Repeater::new("members")
    .schema([
        Toggle::new("is_owner")
            .fix_indistinct_state(true),
    ])
```

<DynamicSetting language="rust" methods="fix_indistinct_state()" expressions="none" />

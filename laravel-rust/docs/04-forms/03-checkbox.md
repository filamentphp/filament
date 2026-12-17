---
title: Checkbox
---

## Introduction

A checkbox starts unchecked. It submits `true` when checked and `false` when unchecked:

```rust
use filament::forms::Checkbox;

Checkbox::new("is_admin")
```

Use a `bool` in your submission type:

```rust
use serde::Deserialize;

#[derive(Deserialize)]
struct Settings {
    is_admin: bool,
}
```

When filling the form, blank values, `false`, `0` and `"0"` leave the box unchecked. Other values, including the string `"false"`, check it.

See [forms](overview) for filling, submitting, visibility, labels and callbacks.

## Setting a default value

You may check the box with `default(true)` when the form has no value for the field:

```rust
use filament::forms::Checkbox;

Checkbox::new("is_subscribed")
    .default(true)
```

<DynamicSetting language="rust" methods="default()" expressions="server" />

## Positioning the label above

By default, the label sits beside the box. You may place it above the box with `inline(false)`:

```rust
use filament::forms::Checkbox;

Checkbox::new("is_admin")
    .inline(false)
```

[`inline_label()`](overview#displaying-a-fields-label-inline) takes precedence over `inline()`.

<DynamicSetting language="rust" methods="inline()" expressions="browser" />

## Checkbox validation

An unchecked box has a value, `false`, so [`required(true)`](validation) accepts it. Use `accepted(true)` to require `true` or `declined(true)` to require `false`.

### Accepted validation

You may require the box to be checked with the `accepted()` method:

```rust
use filament::forms::Checkbox;

Checkbox::new("terms_of_service")
    .accepted(true)
```

You may pass a condition to apply the rule only to business accounts:

```rust
use filament::expression::state;
use filament::forms::Checkbox;

Checkbox::new("terms_of_service")
    .accepted(state("is_business").is_true())
```

<DynamicSetting language="rust" methods="accepted()" expressions="server" />

### Declined validation

You may require the box to be unchecked with `declined(true)`. Like `accepted()`, it takes a condition:

```rust
use filament::forms::Checkbox;

Checkbox::new("is_under_18")
    .declined(true)
```

<DynamicSetting language="rust" methods="declined()" expressions="server" />

## Allowing one checked item in a repeater

Inside a [repeater](repeater), `fix_indistinct_state(true)` unchecks the box in the other items when the user checks it in one. It also makes the checkbox [`distinct()`](repeater#distinct-state-validation) and `live(true)`:

```rust
use filament::forms::{Checkbox, Repeater};

Repeater::new("members")
    .schema([
        Checkbox::new("is_owner")
            .fix_indistinct_state(true),
    ])
```

<DynamicSetting language="rust" methods="fix_indistinct_state()" expressions="none" />

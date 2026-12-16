---
title: Checkbox
---

## Introduction

The checkbox allows you to interact with a boolean value. It holds `true` or `false`, starts unchecked, and submits `false` when unchecked, which decodes as a `bool`:

```rust
use filament::forms::Checkbox;

Checkbox::new("is_admin")
```

```rust
use serde::Deserialize;

#[derive(Deserialize)]
struct Settings {
    is_admin: bool,
}
```

A loaded value checks the box unless it's blank, `false`, `0` or `"0"`, so `1`, `"1"` and `"true"` check it, and `null`, an empty string or an empty list leaves it unchecked.

See [forms](overview) for filling, submitting, visibility, labels and callbacks.

## Setting a default value

You may check the box by default with the `default()` method:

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

As well as the rules on the [validation](validation) page, a checkbox has rules for whether it must be checked. Because `false` is a value, `required(true)` accepts an unchecked box.

### Accepted validation

You may require the box to be checked with the `accepted()` method:

```rust
use filament::forms::Checkbox;

Checkbox::new("terms_of_service")
    .accepted(true)
```

You may pass a condition to apply the rule only sometimes:

```rust
use filament::expression::state;
use filament::forms::Checkbox;

Checkbox::new("terms_of_service")
    .accepted(state("is_business").is_true())
```

<DynamicSetting language="rust" methods="accepted()" expressions="server" />

### Declined validation

You may require the box to be unchecked with the `declined()` method:

```rust
use filament::forms::Checkbox;

Checkbox::new("is_under_18")
    .declined(true)
```

<DynamicSetting language="rust" methods="declined()" expressions="server" />

## Allowing one checked item in a repeater

Inside a [repeater](repeater), `fix_indistinct_state()` unchecks the box in the other items when the user checks it in one. It also makes the checkbox `distinct()` and `live()`:

```rust
use filament::forms::{Checkbox, Repeater};

Repeater::new("members")
    .schema([Checkbox::new("is_owner").fix_indistinct_state(true)])
```

<DynamicSetting language="rust" methods="fix_indistinct_state()" expressions="none" />

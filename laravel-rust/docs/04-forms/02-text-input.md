---
title: Text input
---

## Introduction

The text input allows you to interact with a string:

```rust
use filament::forms::TextInput;

TextInput::new("name")
```

An empty text input submits `null`, not an empty string, so the value you save is `None` when the user leaves it blank:

```rust
use serde::Deserialize;

#[derive(Deserialize)]
struct Settings {
    site_name: String,
    support_email: Option<String>,
}
```

## Setting the input type

You may set what the input holds using the `input_type()` method, with one of `InputType::Text` (the default), `Email`, `Password`, `Tel`, `Url`, `Numeric` or `Integer`. It sets the HTML input type, so phones show a matching keyboard, and the `Email`, `Tel` and `Url` types also validate the value. The `email()`, `password()`, `tel()` and `url()` methods are shortcuts, and [numbers](#accepting-numbers) have their own:

```rust
use filament::forms::TextInput;

TextInput::new("support_email")
    .email()
```

Filament validates an email address and a URL with the same `email` and `url` rules as your app's own validation, so both accept the same values. A URL must use `http` or `https`, and a phone number may hold digits, spaces, `+`, `-`, `.`, `/` and a bracketed area code.

<DynamicSetting language="rust" methods="input_type()" expressions="browser" />

Switching between text and numbers converts the existing value. Invalid decimal text stays editable, and dynamic types must settle after conversion.

For example, choose a type from another field's value:

```rust
use filament::expression::{case, state, switch};
use filament::forms::{InputType, TextInput};

TextInput::new("contact")
    .input_type(switch(state("contact_by"), InputType::Text, [
        case("email", InputType::Email),
        case("phone", InputType::Tel),
    ]))
```

### Hiding what the user types

You may hide what the user types, for a password, using the `password()` method:

```rust
use filament::forms::TextInput;

TextInput::new("password")
    .password()
```

> [!WARNING]
> `password()` only hides the text on screen. The value still reaches the browser when the form fills or a hook sets it, so leave passwords out of the form's [`fill_using()`](overview#filling-a-form), and hash them with [`submit_using()`](overview#changing-a-fields-submitted-value) or in the form's submit handler.

#### Letting users reveal the password

You may add a button that reveals and hides what the user types, so they can check a long password, using the `revealable()` method:

```rust
use filament::forms::TextInput;

TextInput::new("password")
    .password()
    .revealable(true)
```

> [!WARNING]
> Revealing only changes what the screen shows. Do not fill or log passwords; the [password warning](#hiding-what-the-user-types) still applies.

The button shows only while the input's type is a password, and it's disabled while the field is. The password is hidden again when the form submits, the type changes, or the field is disabled. Revealing doesn't change how the value is validated or submitted.

<DynamicSetting language="rust" methods="revealable()" expressions="browser" />

## Accepting numbers

You may accept only numbers using the `numeric()` method, or only whole numbers using the `integer()` method. The input then holds a number instead of text, with buttons that step it up and down, and the up and down arrow keys step it too:

```rust
use filament::forms::TextInput;

TextInput::new("quantity")
    .integer()
    .min_value(1)
    .max_value(100)
```

A numeric input submits its number as decimal text, such as `"19.99"`. An integer input submits a JSON integer. Either submits `null` when the user leaves it empty:

```rust
use serde::Deserialize;

#[derive(Deserialize)]
struct Product {
    quantity: i64,
    price: String,
    weight: Option<String>,
}
```

Decode a numeric value into `String`, or into a decimal type such as `rust_decimal::Decimal` with its string deserializer. To store it as a float, convert it in [`submit_using()`](overview#changing-a-fields-submitted-value).

The browser holds the value as a JavaScript number. Filament rejects a numeric value whose shortest decimal representation has more than 15 significant digits and an integer beyond ±9007199254740991. Conversion to a number happens before validation, so filled or typed decimal text can already have rounded. Do not use a numeric input when you need to preserve arbitrary-precision decimal text. A numeric value submits as the shortest text that reads back as its number, so `19.90` submits `"19.9"`.

### Setting the minimum and maximum value

You may set the lowest and highest number the input accepts using the `min_value()` and `max_value()` methods. The step buttons stop at them, a typed number outside them moves to the nearest one when the user leaves the input, and Filament validates them when the form submits:

```rust
use filament::forms::TextInput;

TextInput::new("discount")
    .numeric()
    .min_value(0)
    .max_value(100)
```

A closure returns `Some` number, or `None` for no limit.

<DynamicSetting language="rust" methods="min_value() max_value()" expressions="browser" />

### Setting the step

The input steps by `1` until you set another step using the `step()` method. The value must land on a step, counted from `min_value()`, or from 0 without one, so a numeric input accepts only whole numbers until you set a smaller step, such as `0.01` for an amount of money:

```rust
use filament::forms::TextInput;

TextInput::new("price")
    .numeric()
    .min_value(0)
    .step(0.01)
```

A typed number snaps to the nearest step when the user leaves the input. A step that isn't positive counts as `1`.

<DynamicSetting language="rust" methods="step()" expressions="browser" />

## Copying the input value

Use `copyable(true)` to show a copy button. Copying requires a secure context, such as HTTPS, a user gesture and browser Clipboard API support. Enable it only for values the user may copy. The button copies the displayed text, including unsaved edits, without the prefix or suffix. Disabled inputs cannot be copied. Users must first reveal a password using the toggle enabled by `revealable(true)`.

```rust
use filament::forms::TextInput;

TextInput::new("reference")
    .copyable(true)
    .copy_message("Reference copied")
    .copy_message_duration(3000)
```

Copying is off by default. The success message defaults to `Copied!` and remains visible for `2000` milliseconds. It is announced politely to assistive technology. If copying is unavailable or fails, the field shows guidance to copy manually; it does not report success. Copying does not call a server action, retrieve another value or send a notification.

<DynamicSetting language="rust" methods="copyable() copy_message() copy_message_duration()" expressions="browser" />

Each setter replaces only its own setting. For example, `copyable(false)` disables copying without resetting the message or duration; a later `copyable(true)` uses those settings again. Replaced callbacks do not run. Duration callbacks and expressions return `f64` milliseconds.

## Setting the default value

You may set the value the input starts with when the form has none, using the `default()` method:

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .default("My site")
```

Filament uses the default when the form's [fill](overview#filling-a-form) has no value for the field, including in a new [repeater](repeater) item. When a field appears while you're editing an existing record with [model persistence](persistence#mapping-allowed-attributes), its stored value, including `null`, takes precedence over the default.

<DynamicSetting language="rust" methods="default()" expressions="server" />

It reads the fields before this one as already filled.

## Setting a placeholder

You may set the text shown in the empty input using the `placeholder()` method:

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .placeholder("Acme Inc.")
```

<DynamicSetting language="rust" methods="placeholder()" expressions="browser" />

An empty text shows no placeholder:

```rust
use filament::expression::{case, state, switch};
use filament::forms::TextInput;

TextInput::new("city")
    .placeholder(switch(state("country"), "", [case("gb", "London"), case("fr", "Paris")]))
```

## Adding affix text aside the field

You may place text before and after the input using the `prefix()` and `suffix()` methods:

```rust
use filament::forms::TextInput;

TextInput::new("domain")
    .prefix("https://")
    .suffix(".com")
```

<DynamicSetting language="rust" methods="prefix() suffix()" expressions="browser" />

For example, choose a unit from another field's value. An empty text shows no affix:

```rust
use filament::expression::{state, when};
use filament::forms::TextInput;

TextInput::new("weight")
    .suffix(when(state("unit").is("lb"), "lb", "kg"))
```

## Limiting the length of the text

You may limit the value to a number of characters using the `max_length()` method. The input stops the user typing more, and Filament validates the length when the form submits:

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .max_length(255)
```

Filament counts characters, not bytes, so `"café"` is 4 characters long. Passing `0` removes the limit.

<DynamicSetting language="rust" methods="max_length()" expressions="browser" />

### Requiring a minimum length

You may require a filled value to have at least a number of characters using the `min_length()` method. Filament validates it when the form submits:

```rust
use filament::forms::TextInput;

TextInput::new("password")
    .password()
    .min_length(8)
```

Filament counts characters, not bytes. An empty value passes unless the field is required. Passing `0` removes the minimum, and numeric and integer inputs ignore it.

<DynamicSetting language="rust" methods="min_length()" expressions="browser" />

### Requiring an exact length

You may require an exact number of characters using the `length()` method, which sets both the minimum and the maximum:

```rust
use filament::forms::TextInput;

TextInput::new("pin")
    .length(4_usize)
```

<DynamicSetting language="rust" methods="length()" expressions="browser" />

For example, vary the limit by plan:

```rust
use filament::expression::{state, when};
use filament::forms::TextInput;

TextInput::new("headline")
    .max_length(when(state("plan").is("pro"), 255_usize, 60))
```

A number in an expression needs the setting's type, such as `255_usize`, since Rust would otherwise read it as an `i32`.

## Suggesting values with a datalist

You may suggest values as the user types, such as manufacturers or recently used tags, using the `datalist()` method:

```rust
use filament::forms::TextInput;

TextInput::new("manufacturer")
    .datalist(["BMW", "Ford", "Mercedes-Benz", "Toyota"])
```

Suggestions don't limit the value: the user can still type anything, and Filament doesn't validate the value against them. To limit the value to a list, use a [select](select) instead.

<DynamicSetting language="rust" methods="datalist()" expressions="browser" />

An empty list suggests nothing.

The whole list is sent to the browser, so only include values the user may see, and keep it short.

Browsers control the suggestions' appearance and matching. Password inputs show none. The list may not zoom, follow high-contrast mode or be announced by screen readers. Use [helper text](overview#adding-helper-text) for essential instructions rather than relying on suggestions.

## Validating text input

As well as [the validation every field has](overview#validating-fields), such as `required()`, the text input validates its own value when the form submits:

- The value must be text, or a number for a numeric or integer input.
- A required text input fails when its value is empty or only whitespace.
- With `min_length()`, a filled value must not have fewer characters than the minimum.
- With `max_length()`, the value must not have more characters than the limit.
- With `email()`, the value must be a valid email address, with `url()` a valid `http` or `https` URL, and with `tel()` a valid phone number.
- With `numeric()` or `integer()`, the value must be within `min_value()` and `max_value()` and land on a `step()`, an integer must be whole, and a numeric value must have no more than 15 significant digits.

Each rule shows its error under the field, using the field's label, such as "The site name field must not be greater than 255 characters."

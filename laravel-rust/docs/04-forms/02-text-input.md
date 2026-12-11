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

You may set what the input holds using the `input_type()` method, with one of `InputType::Text` (the default), `Email`, `Password`, `Search`, `Tel`, `Url`, `Numeric` or `Integer`. It sets the HTML input type, so phones show a matching keyboard, and the `Email`, `Tel` and `Url` types also validate the value. `Search` holds any text, as `Text` does, and browsers may add a button that clears it. The `email()`, `password()`, `tel()` and `url()` methods are shortcuts, and [numbers](#accepting-numbers) have their own:

```rust
use filament::forms::TextInput;

TextInput::new("support_email")
    .email()
```

Filament validates an email address and a URL with the same `email` and `url` rules as your app's own validation, so both accept the same values. A URL must use `http` or `https`, and a phone number may hold digits, spaces, `+`, `-`, `.`, `/` and a bracketed area code.

<DynamicSetting language="rust" methods="input_type()" expressions="browser" />

Switching between text and numbers converts the existing value. Invalid decimal text stays editable, and dynamic types must settle after conversion. See [changing input representations](../../../ui/docs/05-forms.md#changing-input-representations).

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
> Revealing changes only what the screen shows. The value is no safer to fill, log or send back to the browser than with `password()` alone, so the warning above still applies.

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

## Setting the default value

You may set the value the input starts with when the form has none, using the `default()` method:

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .default("My site")
```

The default is used when the form's [fill](overview#filling-a-form) has no value for the field, and when the field appears in a form that has already loaded, such as in a new [repeater](repeater) item.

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

Browsers decide how suggestions look and which of them match what the user has typed, so they differ between browsers and devices. Password inputs show no suggestions. The list doesn't zoom with the page or follow high-contrast mode, and some screen reader and browser pairs, such as NVDA with Firefox, don't announce it, so don't rely on suggestions to tell users what to type: use a placeholder or [helper text](overview#adding-helper-text) for that.

## Making the input read-only

You may let the user focus and copy the value without changing it using the `read_only()` method, which also takes a closure or an [expression](../schemas/expressions):

```rust
use filament::forms::TextInput;

TextInput::new("reference")
    .read_only(true)
```

A read-only input isn't [disabled](overview#disabling-a-field): it still validates and submits, and the value it submits comes from the browser, where the user can change it outside the page. Don't use it to protect a value. Use `disabled()` with a closure that checks the request instead, which keeps the value the server holds.

## Configuring the keyboard and autofill

You may tell browsers and password managers what to fill in using the `autocomplete()` method, with an [HTML `autocomplete` token](https://developer.mozilla.org/en-US/docs/Web/HTML/Reference/Attributes/autocomplete) such as `email`, `one-time-code` or `new-password`, or `off` to ask them not to suggest values. Password managers may ignore `off`:

```rust
use filament::forms::TextInput;

TextInput::new("verification_code")
    .autocomplete("one-time-code")
```

You may choose how a phone's keyboard capitalizes what the user types using the `autocapitalize()` method, with `Autocapitalize::None`, `Sentences`, `Words` or `Characters`, and which keyboard it shows using the `input_mode()` method, with `InputMode::None`, `Text`, `Decimal`, `Numeric`, `Tel`, `Search`, `Email` or `Url`:

```rust
use filament::forms::{Autocapitalize, InputMode, TextInput};

TextInput::new("postcode")
    .autocapitalize(Autocapitalize::Characters)
    .input_mode(InputMode::Text)
```

These settings change only what the browser offers, never what the input accepts: the user can still type any text, and the value isn't converted. To accept only numbers, use [`numeric()` or `integer()`](#accepting-numbers) instead, which validate the value; on those inputs, `input_mode()` replaces the keyboard they choose.

Each method also takes a closure or an [expression](../schemas/expressions). An empty `autocomplete()` text and `None` for the others leave the setting to the browser.

## Text input validation

As well as [the validation every field has](overview#validating-fields), such as `required()`, the text input validates its own value when the form submits:

- The value must be text, or a number for a numeric or integer input.
- A required text input fails when its value is empty or only whitespace.
- With `max_length()`, the value must not have more characters than the limit.
- With `email()`, the value must be a valid email address, with `url()` a valid `http` or `https` URL, and with `tel()` a valid phone number.
- With `numeric()` or `integer()`, the value must be within `min_value()` and `max_value()` and land on a `step()`, an integer must be whole, and a numeric value must have no more than 15 significant digits.

Each rule shows its error under the field, using the field's label, such as "The site name field must not be greater than 255 characters."

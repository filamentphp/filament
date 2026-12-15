---
title: Text input
---

## Introduction

The text input allows you to interact with a string. It submits `null` when empty, so the value you save is `None` when the user leaves it blank:

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
```

```rust
use serde::Deserialize;

#[derive(Deserialize)]
struct Settings {
    site_name: Option<String>,
    support_email: Option<String>,
}
```

See [forms](01-overview.md) for filling, submitting, visibility, labels and callbacks.

## Setting the HTML input type

You may set the type of string using a set of methods. Some, such as `email()`, also provide validation:

```rust
use filament::forms::TextInput;

TextInput::new("support_email")
    .email() // or
    // .numeric()
    // .integer()
    // .password()
    // .tel()
    // .url()
```

Email and HTTP/HTTPS URLs use the same `email` and `url` rules as your app's own validation. [Numeric and integer inputs](#accepting-numbers) hold a number instead of text.

You may instead use the `input_type()` method, with one of `InputType::Text` (the default), `Email`, `Password`, `Tel`, `Url`, `Numeric` or `Integer`:

```rust
use filament::expression::{state, when};
use filament::forms::{InputType, TextInput};

TextInput::new("contact")
    .input_type(when(state("contact_by").is("phone"), InputType::Tel, InputType::Email))
```

<DynamicSetting language="rust" methods="input_type()" expressions="browser" />

The `email()`, `numeric()`, `integer()`, `password()`, `tel()` and `url()` shortcuts take no arguments. Use `input_type()` for a type that changes.

Switching between text and numbers converts the existing value. Invalid decimal text stays editable.

## Setting the HTML input mode

You may set the [`inputmode` attribute](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input#inputmode) of the input using the `input_mode()` method:

```rust
use filament::forms::TextInput;

TextInput::new("verification_code")
    .input_mode("numeric")
```

Without one, numeric and integer inputs choose a number keyboard that suits their step and minimum value.

<DynamicSetting language="rust" methods="input_mode()" expressions="browser" />

## Accepting numbers

`numeric()` accepts only numbers and `integer()` only whole numbers:

```rust
use filament::forms::TextInput;

TextInput::new("quantity")
    .integer()
```

A numeric input submits its number as decimal text, such as `"19.99"`. An integer input submits a JSON integer. Either submits `null` when empty:

```rust
use serde::Deserialize;

#[derive(Deserialize)]
struct Product {
    quantity: i64,
    price: String,
    weight: Option<String>,
}
```

Decode a numeric value into `String`, or into a decimal type such as `rust_decimal::Decimal` with its string deserializer. To store it as a float, convert it in [`submit_using()`](01-overview.md#changing-a-fields-submitted-value).

The browser holds the value as a JavaScript number. Filament rejects a numeric value whose shortest decimal representation has more than 15 significant digits and an integer beyond ±9007199254740991, so don't use a numeric input when you need arbitrary-precision decimal text. A numeric value submits as the shortest text that reads back as its number, so `19.90` submits `"19.9"`.

## Setting the numeric step

You may set the step of a numeric or integer input using the `step()` method:

```rust
use filament::forms::TextInput;

TextInput::new("price")
    .numeric()
    .min_value(0)
    .step(0.01)
```

With a step, the input has buttons and arrow keys that step the value up and down, a typed number snaps to the nearest step when the user leaves the input, and Filament validates that the value lands on a step, counted from `min_value()`, or from 0 without one. Without a step, a numeric input accepts any decimal and has no step buttons, and an integer input steps by `1`. A closure returns `Some` step or `None`, and a step that isn't positive removes it.

<DynamicSetting language="rust" methods="step()" expressions="browser" />

## Autocompleting text

You may allow the text to be [autocompleted by the browser](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input#autocomplete) using the `autocomplete()` method. Pass `"off"` to turn it off:

```rust
use filament::forms::TextInput;

TextInput::new("password")
    .password()
    .autocomplete("new-password")
```

<DynamicSetting language="rust" methods="autocomplete()" expressions="browser" />

### Autocompleting text with a datalist

You may suggest values as the user types using the `datalist()` method. An empty list suggests nothing:

```rust
use filament::forms::TextInput;

TextInput::new("manufacturer")
    .datalist(["BMW", "Ford", "Mercedes-Benz", "Porsche", "Toyota", "Volkswagen"])
```

Suggestions don't limit the value: the user can still type anything, and Filament doesn't validate the value against them. Use a [select](03-select.md) if the value must be one of a list. The whole list is sent to the browser, so only include values the user may see.

Browsers decide how suggestions look and which of them match, and password inputs show none. Some screen reader and browser pairs, such as NVDA with Firefox, don't announce them, so use a placeholder or helper text to tell users what to type.

<DynamicSetting language="rust" methods="datalist()" expressions="browser" />

## Autocapitalizing text

You may allow the text to be [autocapitalized by the browser](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input#autocapitalize) using the `autocapitalize()` method:

```rust
use filament::forms::TextInput;

TextInput::new("name")
    .autocapitalize("words")
```

<DynamicSetting language="rust" methods="autocapitalize()" expressions="browser" />

## Setting a placeholder

You may show text while the input is empty using the `placeholder()` method. Empty text removes it:

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .placeholder("Acme Studio")
```

<DynamicSetting language="rust" methods="placeholder()" expressions="browser" />

## Adding affix text aside the field

You may place text before and after the input using the `prefix()` and `suffix()` methods, without adding it to the value:

```rust
use filament::forms::TextInput;

TextInput::new("domain")
    .prefix("https://")
    .suffix(".com")
```

Use `inline_prefix(true)` and `inline_suffix(true)` to show an affix inside the input instead of beside it:

```rust
use filament::forms::TextInput;

TextInput::new("price")
    .numeric()
    .prefix("€")
    .inline_prefix(true)
```

<DynamicSetting language="rust" methods="prefix() suffix() inline_prefix() inline_suffix()" expressions="browser" />

### Using icons as affixes

You may place an icon before and after the input using the `prefix_icon()` and `suffix_icon()` methods:

```rust
use filament::Heroicon;
use filament::forms::TextInput;

TextInput::new("domain")
    .url()
    .suffix_icon(Heroicon::GlobeAlt)
```

<DynamicSetting language="rust" methods="prefix_icon() suffix_icon()" expressions="browser" />

#### Setting the affix icon's color

Affix icons are gray by default, but you may set a different color using the `prefix_icon_color()` and `suffix_icon_color()` methods:

```rust
use filament::forms::TextInput;
use filament::{Color, Heroicon};

TextInput::new("domain")
    .url()
    .suffix_icon(Heroicon::CheckCircle)
    .suffix_icon_color(Color::Success)
```

<DynamicSetting language="rust" methods="prefix_icon_color() suffix_icon_color()" expressions="browser" />

## Revealable password inputs

When using `password()`, you can also make the input `revealable()`, so that the user can see a plain text version of the password they're typing by clicking a button:

```rust
use filament::forms::TextInput;

TextInput::new("password")
    .password()
    .revealable(true)
```

Masking doesn't protect a value sent to the browser: leave existing passwords out of the fill and hash new ones in your submit handler or with the field's `submit_using()`.

<DynamicSetting language="rust" methods="revealable()" expressions="browser" />

## Allowing the text to be copied to the clipboard

You may make the text copyable, such that clicking on a button next to the input copies the text to the clipboard, and optionally specify a custom confirmation message and duration in milliseconds:

```rust
use filament::forms::TextInput;

TextInput::new("api_key")
    .label("API key")
    .copyable(true)
    .copy_message("Copied!")
    .copy_message_duration(1500)
```

The message defaults to "Copied" and shows for 2000 milliseconds, and is announced to assistive technology. The button copies the displayed text, including unsaved edits, without the prefix or suffix. Disabled inputs can't be copied, and a password must be revealed first. Each setter replaces only its own setting.

<DynamicSetting language="rust" methods="copyable() copy_message() copy_message_duration()" expressions="browser" />

> [!WARNING]
> Copying only works in a secure context, such as HTTPS.

## Trimming whitespace

You can automatically trim whitespace from the beginning and end of the input value using the `trim()` method:

```rust
use filament::forms::TextInput;

TextInput::new("name")
    .trim(true)
```

Trimming applies to validation and the submitted value, without changing the browser value.

<DynamicSetting language="rust" methods="trim()" expressions="none" />

## Making the field read-only

Not to be confused with [disabling the field](01-overview.md#disabling-a-field), you may make the field "read-only" using the `read_only()` method:

```rust
use filament::forms::TextInput;

TextInput::new("reference")
    .read_only(true)
```

A read-only field is still focusable and can be copied, has no disabled styling, and is still submitted, so the browser can change its value. Use [`submitted(false)`](01-overview.md#leaving-a-field-out-of-the-submission) to leave it out.

<DynamicSetting language="rust" methods="read_only()" expressions="browser" />

## Text input validation

As well as the rules in [validating fields](01-overview.md#validating-fields), the value must be text, or a number for a numeric or integer input, and a required text input fails when its value is empty or only whitespace. There are additional rules that are specific to text inputs.

### Length validation

You may limit the length of the input by setting the `min_length()` and `max_length()` methods. They're validated when the form submits, and the maximum also stops the user typing past it:

```rust
use filament::forms::TextInput;

TextInput::new("name")
    .min_length(2)
    .max_length(255)
```

You can also specify the exact length of the input by setting the `length()`:

```rust
use filament::forms::TextInput;

TextInput::new("code")
    .length(8)
```

On a numeric or integer input, these count digits instead of characters. A closure returns `Some` length, or `None` for no limit.

<DynamicSetting language="rust" methods="min_length() max_length() length()" expressions="browser" />

### Size validation

You may validate the minimum and maximum value of a numeric input by setting the `min_value()` and `max_value()` methods:

```rust
use filament::forms::TextInput;

TextInput::new("quantity")
    .integer()
    .min_value(1)
    .max_value(100)
```

On an integer input, or a numeric input with a step, the step buttons stop at them, and a typed number outside them moves to the nearest one when the user leaves the input. A closure returns `Some` number, or `None` for no limit.

<DynamicSetting language="rust" methods="min_value() max_value()" expressions="browser" />

### Phone number validation

When using a `tel()` field, the value will be validated using `^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r ./0-9]*$`. This checks syntax, not whether the number exists.

If you wish to change that, then you can use the `tel_regex()` method, with the [`regex` crate's syntax](https://docs.rs/regex/latest/regex/#syntax):

```rust
use filament::forms::TextInput;

TextInput::new("phone")
    .tel()
    .tel_regex(r"^\+[0-9]{8,15}$")
```

<DynamicSetting language="rust" methods="tel_regex()" expressions="none" />

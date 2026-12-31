---
title: Text input
---

## Introduction

The text input allows you to interact with a string. It submits `null` when empty, which decodes as `None`:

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

See [forms](overview) for filling, submitting, visibility, labels and callbacks.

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

[Numeric and integer inputs](#accepting-numbers) hold a number instead of text unless you configure a [mask](#input-masking), [stripping or trimming](#stripping-characters).

You may instead use the `input_type()` method, with one of `InputType::Text` (the default), `Email`, `Password`, `Tel`, `Url`, `Numeric` or `Integer`:

```rust
use filament::expression::{state, when};
use filament::forms::{InputType, TextInput};

TextInput::new("contact")
    .input_type(when(state("contact_by").is("phone"), InputType::Tel, InputType::Email))
```

<DynamicSetting language="rust" methods="input_type()" expressions="browser" />

The `email()`, `numeric()`, `integer()`, `password()`, `tel()` and `url()` shortcuts take no arguments. Use `input_type()` for a type that changes.

## Setting the HTML input mode

You may set the [`inputmode` attribute](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input#inputmode) of the input using the `input_mode()` method:

```rust
use filament::forms::TextInput;

TextInput::new("verification_code")
    .input_mode("numeric")
```

<DynamicSetting language="rust" methods="input_mode()" expressions="browser" />

## Accepting numbers

`numeric()` accepts only numbers and `integer()` only whole numbers:

```rust
use filament::forms::TextInput;

TextInput::new("quantity")
    .integer()
```

A numeric input submits decimal text, such as `"19.99"`. An integer input submits a JSON integer:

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

A numeric value may have up to 15 significant digits and an integer may be up to ±9007199254740991. Trailing zeros are dropped, so `19.90` submits `"19.9"`.

[`validation_messages()`](validation#validation-messages) replaces these checks' messages by rule name, such as `numeric`, `multiple_of` or `significant_digits`.

## Setting the numeric step

You may set the step of a numeric or integer input using the `step()` method:

```rust
use filament::forms::TextInput;

TextInput::new("price")
    .numeric()
    .min_value(0)
    .step(0.01)
```

Filament validates that the value lands on a step, counted from `min_value()` or 0. A step that isn't positive removes it.

If stepping would require more than 15 digits, Filament hides the step buttons so you can edit the value without rounding it.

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

You may suggest values as the user types using the `datalist()` method:

```rust
use filament::forms::TextInput;

TextInput::new("manufacturer")
    .datalist(["BMW", "Ford", "Mercedes-Benz", "Porsche", "Toyota", "Volkswagen"])
```

The user may still type any value, so use a [select](select) if it must be one of a list. The whole list is sent to the browser, so only include values the user may see.

Some screen readers don't announce suggestions, so tell users what to type with a placeholder or helper text.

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

You may show text while the input is empty using the `placeholder()` method:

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

Affix icons use the input's icon size and are decorative. If the icon conveys information, include it in the label, helper text or visible affix text.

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

### Using actions as affixes

Prefix and suffix actions default to small icon buttons. Give each action an icon or choose another trigger. Pass an `ActionGroup` to show several actions in a menu.

Suffix actions appear in the order you add them, before the built-in password reveal, copy and number step buttons.

Use `prefix_action()` or `suffix_action()` to place an [action](../actions/overview) before or after the input. Each call adds another action. Use `prefix_actions()` or `suffix_actions()` to add several at once:

```rust
use filament::actions::Action;
use filament::forms::TextInput;
use filament::Heroicon;

TextInput::new("sku")
    .suffix_action(
        Action::new("viewProducts")
            .icon(Heroicon::MagnifyingGlass)
            .url("/admin/products"),
    )
```

<DynamicSetting language="rust" methods="prefix_action() suffix_action() prefix_actions() suffix_actions()" expressions="none" />

## Revealable password inputs

When using `password()`, you can also make the input `revealable()`, so that the user can see a plain text version of the password they're typing by clicking a button:

```rust
use filament::forms::TextInput;

TextInput::new("password")
    .password()
    .revealable(true)
```

The browser receives the value even while it's masked, so don't fill existing passwords, and hash new ones in your submit handler or `submit_using()`.

<DynamicSetting language="rust" methods="revealable()" expressions="browser" />

## Allowing the text to be copied to the clipboard

Use `copyable()` to add a button next to the input that copies its text to the clipboard. You may customize the confirmation message using `copy_message()`:

```rust
use filament::forms::TextInput;

TextInput::new("api_key")
    .label("API key")
    .copyable(true)
    .copy_message("Copied!")
```

The button copies the text in the input, without its affixes. A password must be revealed first.

<DynamicSetting language="rust" methods="copyable() copy_message()" expressions="browser" />

> [!WARNING]
> Copying only works in a secure context, such as HTTPS.

## Input masking

You may use the `mask()` method to format the text as the user types:

```rust
use filament::forms::TextInput;

TextInput::new("birthday")
    .mask("99/99/9999")
    .placeholder("MM/DD/YYYY")
```

In a pattern, `9` takes a digit, `a` takes a letter in any alphabet and `*` takes either. Other characters are added as the user reaches them, and characters that don't fit are dropped.

<DynamicSetting language="rust" methods="mask()" expressions="browser" />

A closure returns a pattern or a `Mask`, or an `Option` of one, where `None` sends no mask, and an expression returns a pattern.

The input holds the formatted text, such as `(555) 123-4567`, which [`context.get()`](overview#changing-a-fields-submitted-value) reads. Use [`strip_characters()`](#stripping-characters) to remove the mask's characters, so validation and your submit handler receive `5551234567`:

```rust
use filament::forms::TextInput;

TextInput::new("phone")
    .tel()
    .mask("(999) 999-9999")
    .strip_characters(["(", ")", " ", "-"])
    .length(10)
```

The mask only guides typing, so the server validates whatever the browser submits with the field's rules. A value you fill shows formatted when formatting drops none of its characters, and is submitted unchanged until the user edits it.

### Using a dynamic mask

To change the pattern as the user types, [register a dynamic mask](../../../ui/docs/04-custom-fields.md#registering-dynamic-masks) in your frontend and pass its name to `Mask::new()`:

```rust
use filament::forms::{Mask, TextInput};

TextInput::new("card_number")
    .mask(Mask::new("cardNumber"))
    .strip_characters(" ")
```

You may pass a JSON object of values to the registered mask using `arguments()`, such as `Mask::new("cardNumber").arguments(json!({ "issuer": "amex" }))`.

### Masking amounts

`Mask::money()` groups thousands and limits the decimals as the user types. On a numeric input, strip the thousands separator so the server can read the number:

```rust
use filament::forms::{Mask, TextInput};

TextInput::new("amount")
    .numeric()
    .mask(Mask::money())
    .strip_characters(",")
```

You may set the decimal separator (`.` by default) using `money_decimal_separator()`, the thousands separator (`,`, or `.` when the decimal separator is `,`) using `money_thousands_separator()` and the precision (2 decimals by default) using `money_precision()`.

A masked numeric input shows a text box instead of step buttons. Use a text input for a `,` decimal separator, because a numeric input can't read `1234,56`.

## Stripping characters

You may use `strip_characters()` to remove a string or a list of strings before validation. For example, `$1,200` submits as `"1200"`:

```rust
use filament::forms::TextInput;

TextInput::new("amount")
    .numeric()
    .strip_characters(["$", ","])
    .trim(true)
```

Filament removes each literal string in order. A closure returns a `Vec<String>`. Use `without_strip_characters()` to stop stripping characters.

<DynamicSetting language="rust" methods="strip_characters()" expressions="none" />

## Trimming whitespace

You can automatically trim whitespace from the beginning and end of the input value using the `trim()` method:

```rust
use filament::forms::TextInput;

TextInput::new("name")
    .trim(true)
```

Filament strips characters, then trims whitespace, then validates the result. Empty text becomes `null`. Neither setting changes what you type, and both are off by default, including on passwords. Pass `false` to turn trimming off.

Laravel's default middleware trims even `state.password` before Filament receives it. [Configure input middleware](../introduction/installation#preserving-form-input) to preserve spaces and empty strings. Exceptions match literal paths only, not generated repeater keys.

With either setting, numeric inputs use a text box instead of step buttons so you can enter formatted amounts. The server cleans the text before parsing the number and checking the step, range and precision.

<DynamicSetting language="rust" methods="trim()" expressions="none" />

## Making the field read-only

Not to be confused with [disabling the field](overview#disabling-a-field), you may make the field "read-only" using the `read_only()` method:

```rust
use filament::forms::TextInput;

TextInput::new("reference")
    .read_only(true)
```

A read-only field is still focusable and submitted, so the browser can change its value. Use [`submitted(false)`](overview#leaving-a-field-out-of-the-submission) to leave it out.

<DynamicSetting language="rust" methods="read_only()" expressions="browser" />

## Text input validation

As well as all rules listed in [validating fields](overview#validating-fields), there are additional rules that are specific to text inputs.

### Length validation

You may limit the length of the input by setting the `min_length()` and `max_length()` methods:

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

Use a positive integer, or `0` to remove a limit. Text lengths count Unicode code points: `🙂` and `é` each count as one, while `e` followed by a combining accent counts as two. The browser limits typing and pasting unless you configure stripping or trimming, in which case the server checks the cleaned text.

On a numeric or integer input, the converted number must contain only digits, without a minus sign or decimal point. Use a text input for codes where leading zeros matter.

You can [customize the messages](validation#validation-messages) with `min`, `max` and `size` for text or `min_digits`, `max_digits` and `digits` for numbers.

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

A closure may return a number, such as `Ok(10.0)`. If the limit doesn't always apply, return `Ok(Some(value))` to set it or `Ok(None)` to remove it:

```rust
use filament::Context;
use filament::forms::TextInput;

TextInput::new("quantity")
    .integer()
    .min_value(1)
    .max_value(|context: Context| async move {
        Ok((context.get_string("delivery").as_deref() == Some("express")).then_some(10.0))
    })
```

<DynamicSetting language="rust" methods="min_value() max_value()" expressions="browser" />

### Phone number validation

When using a `tel()` field, the value will be validated using `^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r ./0-9]*$`.

If you wish to change that, then you can use the `tel_regex()` method, with the [`regex` crate's syntax](https://docs.rs/regex/latest/regex/#syntax):

```rust
use filament::forms::TextInput;

TextInput::new("phone")
    .tel()
    .tel_regex(r"^\+[0-9]{8,15}$")
```

Pass an empty string to restore the default. An invalid pattern raises a configuration error at registration or when the callback runs. Use the `regex` key in `validation_messages()` to change the message for a number that doesn't match.

<DynamicSetting language="rust" methods="tel_regex()" expressions="none" />

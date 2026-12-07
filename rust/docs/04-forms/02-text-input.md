---
title: Text input
---

## Introduction

The text input allows you to interact with a string:

```rust
use filament::forms::TextInput;

TextInput::new("name")
```

Until you [set a label](overview#setting-a-fields-label), the text input's label comes from its name, so `support_email` is labelled "Support email".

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

You may set what the input holds using the `input_type()` method, with one of `InputType::Text` (the default), `Email`, `Password`, `Tel` or `Url`. It sets the HTML input type, so phones show a matching keyboard, and the `Email`, `Tel` and `Url` types also validate the value. The `email()`, `password()`, `tel()` and `url()` methods are shortcuts:

```rust
use filament::forms::TextInput;

TextInput::new("support_email")
    .email()
```

Filament validates an email address and a URL with the same `email` and `url` rules as your app's own validation, so both accept the same values. A URL must use `http` or `https`, and a phone number may hold digits, spaces, `+`, `-`, `.`, `/` and a bracketed area code.

As well as a fixed value, the `input_type()` method has an `input_type_using()` twin, which takes a callback to work out the type each time the form renders and validates. The callback receives the [`Context`](overview#field-callbacks), so it can read the request and the form's state:

```rust
use filament::forms::{InputType, TextInput};

TextInput::new("contact")
    .input_type_using(|context| async move {
        Ok(match context.get_string("contact_method").as_deref() {
            Some("email") => InputType::Email,
            Some("phone") => InputType::Tel,
            _ => InputType::Text,
        })
    })
```

When another field decides the value, make that field [`live()`](live-updates) so the form renders again as soon as it changes.

### Hiding what the user types

You may hide what the user types, for a password, using the `password()` method:

```rust
use filament::forms::TextInput;

TextInput::new("password")
    .password()
```

> [!WARNING]
> `password()` only hides the text on screen. The value still reaches the browser when the form fills or a hook sets it, so leave passwords out of the form's [`fill_using()`](overview#filling-a-form), and hash them with [`submitted_state_using()`](overview#changing-a-fields-submitted-value) or in the form's submit handler.

## Setting the default value

You may set the value the input starts with when the form has none, using the `default()` method:

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .default("My site")
```

The default is used when the form's [fill](overview#filling-a-form) has no value for the field, and when the field appears in a form that has already loaded, such as in a new [repeater](repeater) item.

As well as a fixed value, the `default()` method has a `default_using()` twin, which takes a callback to work out the value when the field needs one. The callback reads the fields before this one as already filled.

## Setting a placeholder

You may set the text shown in the empty input using the `placeholder()` method:

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .placeholder("Acme Inc.")
```

As well as a fixed value, the `placeholder()` method has a `placeholder_using()` twin, which takes a callback to work out the text each time the form renders. An empty text shows no placeholder:

```rust
use filament::forms::TextInput;

TextInput::new("city")
    .placeholder_using(|context| async move {
        Ok(match context.get_string("country").as_deref() {
            Some("gb") => "London".to_owned(),
            Some("fr") => "Paris".to_owned(),
            _ => String::new(),
        })
    })
```

## Adding affix text aside the field

You may place text before and after the input using the `prefix()` and `suffix()` methods:

```rust
use filament::forms::TextInput;

TextInput::new("domain")
    .prefix("https://")
    .suffix(".com")
```

As well as fixed values, the `prefix()` and `suffix()` methods have `prefix_using()` and `suffix_using()` twins, which take a callback to work out the text each time the form renders, such as a unit that another field chooses. An empty text shows no affix:

```rust
use filament::forms::TextInput;

TextInput::new("weight")
    .suffix_using(|context| async move {
        Ok(context.get_string("unit").unwrap_or_else(|| "kg".to_owned()))
    })
```

## Limiting the length of the text

You may limit the value to a number of characters using the `max_length()` method. The input stops the user typing more, and Filament validates the length when the form submits:

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .max_length(255)
```

Filament counts characters, not bytes, so `"café"` is 4 characters long. Passing `0` removes the limit.

As well as a fixed value, the `max_length()` method has a `max_length_using()` twin, which takes a callback to work out the limit each time the form renders and validates:

```rust
use filament::forms::TextInput;

TextInput::new("headline")
    .max_length_using(|context| async move {
        Ok(if context.get_string("plan").as_deref() == Some("pro") { 255 } else { 60 })
    })
```

## Text input validation

As well as [the validation every field has](overview#validating-fields), such as `required()`, the text input validates its own value when the form submits:

- The value must be text. A filled number becomes text in the input, so `42` fills it as `"42"`.
- A required text input fails when its value is empty or only whitespace.
- With `max_length()`, the value must not have more characters than the limit.
- With `email()`, the value must be a valid email address, with `url()` a valid `http` or `https` URL, and with `tel()` a valid phone number.

Each rule shows its error under the field, using the field's label, such as "The site name field must not be greater than 255 characters."

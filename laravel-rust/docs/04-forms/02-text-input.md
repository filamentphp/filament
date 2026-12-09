---
title: Text input
---

## Introduction

The text input allows you to interact with a string:

```rust
use filament_laravel::forms::TextInput;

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

You may set what the input holds using the `input_type()` method, with one of `InputType::Text` (the default), `Email`, `Password`, `Tel` or `Url`. It sets the HTML input type, so phones show a matching keyboard, and the `Email`, `Tel` and `Url` types also validate the value. The `email()`, `password()`, `tel()` and `url()` methods are shortcuts:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("support_email")
    .email()
```

Filament validates an email address and a URL with the same `email` and `url` rules as your app's own validation, so both accept the same values. A URL must use `http` or `https`, and a phone number may hold digits, spaces, `+`, `-`, `.`, `/` and a bracketed area code.

The `input_type()` method also takes a closure or an [expression](../schemas/expressions), such as a type that another field chooses, which the browser follows as the user changes it:

```rust
use filament_laravel::expression::{case, state, switch};
use filament_laravel::forms::{InputType, TextInput};

TextInput::new("contact")
    .input_type(switch(state("contact_by"), InputType::Text, [
        case("email", InputType::Email),
        case("phone", InputType::Tel),
    ]))
```

### Hiding what the user types

You may hide what the user types, for a password, using the `password()` method:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("password")
    .password()
```

> [!WARNING]
> `password()` only hides the text on screen. The value still reaches the browser when the form fills or a hook sets it, so leave passwords out of the form's [`fill_using()`](overview#filling-a-form), and hash them with [`submit_using()`](overview#changing-a-fields-submitted-value) or in the form's submit handler.

#### Letting users reveal the password

You may add a button that reveals and hides what the user types, so they can check a long password, using the `revealable()` method:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("password")
    .password()
    .revealable(true)
```

> [!WARNING]
> Revealing changes only what the screen shows. The value is no safer to fill, log or send back to the browser than with `password()` alone, so the warning above still applies.

The button shows only while the input's type is a password, and it's disabled while the field is. The password is hidden again when the form submits, the type changes, or the field is disabled. Revealing doesn't change how the value is validated or submitted.

The `revealable()` method also takes a closure or an [expression](../schemas/expressions).

## Setting the default value

You may set the value the input starts with when the form has none, using the `default()` method:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("site_name")
    .default("My site")
```

The default is used when the form's [fill](overview#filling-a-form) has no value for the field, and when the field appears in a form that has already loaded, such as in a new [repeater](repeater) item.

The `default()` method also takes a closure or an expression, which the server works out when the field needs a value. It reads the fields before this one as already filled.

## Setting a placeholder

You may set the text shown in the empty input using the `placeholder()` method:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("site_name")
    .placeholder("Acme Inc.")
```

The `placeholder()` method also takes a closure or an [expression](../schemas/expressions). An empty text shows no placeholder:

```rust
use filament_laravel::expression::{case, state, switch};
use filament_laravel::forms::TextInput;

TextInput::new("city")
    .placeholder(switch(state("country"), "", [case("gb", "London"), case("fr", "Paris")]))
```

## Adding affix text aside the field

You may place text before and after the input using the `prefix()` and `suffix()` methods:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("domain")
    .prefix("https://")
    .suffix(".com")
```

The `prefix()` and `suffix()` methods also take a closure or an [expression](../schemas/expressions), such as a unit that another field chooses. An empty text shows no affix:

```rust
use filament_laravel::expression::{state, when};
use filament_laravel::forms::TextInput;

TextInput::new("weight")
    .suffix(when(state("unit").is("lb"), "lb", "kg"))
```

## Limiting the length of the text

You may limit the value to a number of characters using the `max_length()` method. The input stops the user typing more, and Filament validates the length when the form submits:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("site_name")
    .max_length(255)
```

Filament counts characters, not bytes, so `"café"` is 4 characters long. Passing `0` removes the limit.

The `max_length()` method also takes a closure or an [expression](../schemas/expressions):

```rust
use filament_laravel::expression::{state, when};
use filament_laravel::forms::TextInput;

TextInput::new("headline")
    .max_length(when(state("plan").is("pro"), 255_usize, 60))
```

A number in an expression needs the setting's type, such as `255_usize`, since Rust would otherwise read it as an `i32`.

## Suggesting values with a datalist

You may suggest values as the user types, such as manufacturers or recently used tags, using the `datalist()` method:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("manufacturer")
    .datalist(["BMW", "Ford", "Mercedes-Benz", "Toyota"])
```

Suggestions don't limit the value: the user can still type anything, and Filament doesn't validate the value against them. To limit the value to a list, use a [select](select) instead.

The `datalist()` method also takes a closure, such as one that loads recently used values, or an [expression](../schemas/expressions). An empty list suggests nothing.

The whole list is sent to the browser, so only include values the user may see, and keep it short.

Browsers decide how suggestions look and which of them match what the user has typed, so they differ between browsers and devices. Password inputs show no suggestions. The list doesn't zoom with the page or follow high-contrast mode, and some screen reader and browser pairs, such as NVDA with Firefox, don't announce it, so don't rely on suggestions to tell users what to type: use a placeholder or [helper text](overview#adding-helper-text) for that.

## Text input validation

As well as [the validation every field has](overview#validating-fields), such as `required()`, the text input validates its own value when the form submits:

- The value must be text.
- A required text input fails when its value is empty or only whitespace.
- With `max_length()`, the value must not have more characters than the limit.
- With `email()`, the value must be a valid email address, with `url()` a valid `http` or `https` URL, and with `tel()` a valid phone number.

Each rule shows its error under the field, using the field's label, such as "The site name field must not be greater than 255 characters."

---
title: Overview
---

## Introduction

A form holds fields, loads their values, validates them and passes them to your submit handler. Create one with `Form::new()`, passing its [key](../schemas/overview#keys), and add it to a page's schema:

```rust
use filament::Page;
use filament::forms::{Form, TextInput};
use serde::{Deserialize, Serialize};

#[derive(Default, Deserialize, Serialize)]
struct Settings {
    site_name: String,
    support_email: Option<String>,
}

async fn load() -> laravel::Result<Settings> {
    Ok(Settings::default())
}

async fn save(_settings: Settings) -> laravel::Result<()> {
    Ok(())
}

pub fn page() -> Page {
    Page::new("settings").schema([Form::new("settings")
        .fill_using(|_| load())
        .submit(|_, settings: Settings| save(settings))
        .schema([
            TextInput::new("site_name").required(true),
            TextInput::new("support_email").email(),
        ])])
}
```

## Form fields

Filament provides these fields:

- [Text input](text-input)
- [Select](select)
- [Repeater](repeater)

You may also build your own [custom fields](custom-fields).

A field's name is its [state path](../schemas/overview#state-paths) relative to the components around it, and its [key](../schemas/overview#keys) unless you set another.

## Filling a form

You may load the form's initial values each time the page renders, such as a record's attributes, using the `fill_using()` method. The callback returns a value that serializes to a JSON object, such as a struct with a field for each form field:

```rust
use filament::forms::Form;
use serde_json::json;

Form::new("settings")
    .fill_using(|_| async move { Ok(json!({ "site_name": "Acme Inc." })) })
```

Fields without a value there use their default. A `null` in the fill, such as an `Option` that's `None`, counts as a value and replaces the default, so leave the key out, such as with `#[serde(skip_serializing_if = "Option::is_none")]`, to use the default. Each field converts its filled value to the type its React component sends back, so a select's integer ID becomes text, and `null` stays `null`. Returning a value that isn't an object or `null` fails the request with a `500`.

## Submitting a form

You may handle a valid submission using the `submit()` method. The handler receives the [`Context`](#field-callbacks) and the values of the form's enabled, visible fields, nested by state path and decoded into a type:

```rust
use filament::forms::Form;
use serde::Deserialize;

#[derive(Deserialize)]
struct Settings {
    site_name: String,
    support_email: Option<String>,
}

Form::new("settings")
    .submit(|_, settings: Settings| async move {
        // Save `settings`...
        Ok(())
    })
```

Submitting runs the hooks of any changes not yet sent, validates the values and calls the handler, in one request. The form then shows the values that `fill_using()` loads.

An empty text input and an empty select submit `null`, so their fields in the type need an `Option` unless they're required. A disabled or hidden field isn't submitted, so its field in the type needs `#[serde(default)]` or an `Option`.

### Returning validation errors from the submit handler

An error the handler returns fails the request, such as `laravel::abort(409)`, except an `InvalidInput`, whose messages show under the fields whose state paths it names, as validation messages do:

```rust
use filament::forms::Form;
use laravel::validation::InvalidInput;
use serde::Deserialize;

#[derive(Deserialize)]
struct Settings {
    site_name: String,
}

Form::new("settings")
    .submit(|_, settings: Settings| async move {
        if settings.site_name == "admin" {
            return Err(InvalidInput::new().with("site_name", "This name is reserved.").into());
        }

        Ok(())
    })
```

### Changing the submit button's label

You may set the label of the submit button using the `submit_label()` method:

```rust
use filament::forms::Form;

Form::new("settings")
    .submit_label("Save settings")
```

The `submit_label()` method also takes a closure or a [condition](../schemas/overview#working-out-settings-from-the-forms-state), which the server works out each time the page renders.

## Setting a field's label

A field's label comes from its name until you set one, so `support_email` is labelled "Support email". You may set another using the `label()` method:

```rust
use filament::forms::TextInput;

TextInput::new("name")
    .label("Full name")
```

The `label()` method also takes a closure or a [condition](../schemas/overview#working-out-settings-from-the-forms-state), such as a label that follows another field:

```rust
use filament::expr::{state, when};
use filament::forms::TextInput;

TextInput::new("name")
    .label(when(state("type").eq("company"), "Company name", "Full name"))
```

## Adding helper text

You may set the text shown under a field using the `helper_text()` method, which also takes a closure or a [condition](../schemas/overview#working-out-settings-from-the-forms-state). An empty text shows none:

```rust
use filament::forms::TextInput;

TextInput::new("support_email")
    .helper_text("Customers reply to this address.")
```

## Setting the default value of a field

Fields that hold one value, such as the [text input](text-input#setting-the-default-value) and the [select](select#setting-the-default-value), have a `default()` method, which sets the value the field starts with when the form's fill has none.

## Validating fields

You may require a value using the `required()` method, which also takes a closure or a [condition](../schemas/overview#working-out-settings-from-the-forms-state). A blank value fails:

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .required(true)
```

Each field also validates its own value, such as a text input's `max_length()` or a select's options. Validation runs when the form submits, and each error shows under its field, using the field's label.

## Disabling a field

You may stop the user changing a field's value using the `disabled()` method, which also takes a closure or a [condition](../schemas/overview#working-out-settings-from-the-forms-state):

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .disabled(true)
```

A disabled field keeps its initial value, or its default when the fill has none. It isn't submitted, its hook doesn't run, and a method can't change it.

You may submit a disabled field anyway using the `submitted_when_disabled()` method, which also takes a closure or a condition. The submit handler then receives the value the server has for it, not the browser's, so it isn't validated:

```rust
use filament::forms::TextInput;

TextInput::new("slug")
    .disabled(true)
    .submitted_when_disabled(true)
```

When a field that isn't disabled shares its [state path](../schemas/overview#state-paths), such as a variant shown in its place, the path holds the browser's value instead, which is validated.

> [!WARNING]
> The form's state comes from the browser, so when a disabled field protects a value, decide from `context.request()` in a closure, such as the user's permissions, not from the form's state or a condition.

## Hiding a field

You may hide a field using the `hidden()` method, or its opposite `visible()`, which also take a closure or a [condition](../schemas/overview#working-out-settings-from-the-forms-state):

```rust
use filament::expr::state;
use filament::forms::TextInput;

TextInput::new("company_name")
    .visible(state("type").eq("company"))
```

A hidden field isn't validated or submitted, and its methods can't be called. It keeps its place, so it shows there again. A field that a condition hides is still sent to the browser, so hide what the user mustn't see with a closure.

You may submit a hidden field anyway using the `submitted_when_hidden()` method, which also takes a closure or a condition. The submit handler receives the browser's value, so the field is still validated:

```rust
use filament::expr::state;
use filament::forms::TextInput;

TextInput::new("company_name")
    .visible(state("type").eq("company"))
    .submitted_when_hidden(true)
```

A field that is both hidden and disabled needs both methods. A [repeater](repeater) that opts in submits the fields inside its items too.

## Changing a field's submitted value

You may transform a field's value before the submit handler receives it using the `submitted_state_using()` method, such as to hash a password. It runs only when the form saves, after validation:

```rust
use filament::forms::TextInput;

TextInput::new("password")
    .password()
    .submitted_state_using(|_, value| async move {
        // Hash `value`...
        Ok(value)
    })
```

### Leaving a field out of the submission

You may leave a field out of the values the submit handler receives by passing `false` to the `submitted()` method. It still validates:

```rust
use filament::forms::TextInput;

TextInput::new("password_confirmation")
    .password()
    .submitted(false)
```

The `submitted()` method also takes a closure or a condition, such as to keep an empty password from replacing the current one:

```rust
use filament::Context;
use filament::forms::TextInput;

TextInput::new("password")
    .password()
    .submitted(|context: Context| async move { Ok(context.get_string("password").is_some()) })
```

## Field callbacks

Every closure, whether it works out a [setting](../schemas/overview#working-out-settings-from-the-forms-state) or is a callback such as `fill_using()` or a hook, receives one `Context`, followed only by its own input, such as a search or a method's arguments:

- `context.request()` is the current request, such as to read the logged-in user.
- `context.get()`, `context.get_string()` and `context.set()` read and write values relative to the component's container, such as a sibling field's name. Each leading `../` leaves one level, such as a [repeater](repeater) item, and a leading `/` starts from the form.
- `context.state()` is the whole form's state, read and written by absolute state path.
- `context.old()`, in a [hook](live-updates#running-a-hook-when-a-field-changes), is the field's value before the change.

Callbacks run each time the form renders, validates or runs a method, so they see the values the user has now. Within one request, the callbacks that work out a form's components and whether its fields are hidden or disabled run once for each set of values, and a form fills once, except after a successful submit, which fills it again.

Each callback gets its own copy of the form's state, so what one sets doesn't reach another, except in [hooks](live-updates#running-a-hook-when-a-field-changes), whose changes reach the browser.

### Authorizing users

The form's state comes from the browser unvalidated. Read the logged-in user from `context.request()` to authorize or scope what a callback returns, and never decide what a user may see or change from the form's state alone.

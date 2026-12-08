---
title: Overview
---

## Introduction

A form holds fields, loads their values, validates them and passes them to your submit handler. Create one with `Form::new()`, passing its [key](../schemas/overview#keys), and add it to a page's schema:

```rust
use filament_laravel::Page;
use filament_laravel::forms::{Form, TextInput};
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
        .submit_using(|_, settings: Settings| save(settings))
        .schema([
            TextInput::new("site_name").required(true),
            TextInput::new("support_email").email(),
        ])])
}
```

For native model writes, you may opt into [persistence](persistence) instead of `fill_using()` and `submit_using()`. Each form then creates or updates its own root and mapped owned relationships. [Model binding](model-binding) alone remains passive.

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
use filament_laravel::forms::Form;
use serde_json::json;

Form::new("settings")
    .fill_using(|_| async move { Ok(json!({ "site_name": "Acme Inc." })) })
```

Fields without a value there use their default. A `null` in the fill, such as an `Option` that's `None`, counts as a value and replaces the default. To use the default, leave the key out, such as with `#[serde(skip_serializing_if = "Option::is_none")]`.

Each field converts its filled value to the type its React component sends back, so a select's integer ID becomes text. Returning a value that isn't an object or `null` fails the request with a `500`.

### Changing a field's filled value

You may transform a loaded value or default using the field's `fill_using()` method. It receives the scoped `Context` and the raw value, before the field normalizes it for the browser:

```rust
use filament_laravel::forms::TextInput;
use serde_json::Value;

TextInput::new("slug")
    .fill_using(|_, value| async move {
        Ok(Value::from(value.as_str().unwrap_or_default().trim().to_lowercase()))
    })
```

The callback also runs for defaults introduced later, such as fields in a new repeater item. It doesn't run on browser-submitted values, values written by hooks or old values. A repeater's callback receives its whole loaded list or object before item keys are assigned; its child fields fill from the transformed items. Each callback gets an isolated copy of the form's state, so return the transformed value instead of setting it through the context. Calling `fill_using()` again replaces the previous callback.

Fields fill in schema order. A callback reading a sibling sees its transformed value if that sibling has already filled, otherwise its raw loaded value or no value if it has no loaded value. Place dependencies earlier in the schema, or normalize shared source data in the form's `fill_using()`.

## Submitting a form

You may handle a valid submission using the `submit_using()` method. The handler receives the [`Context`](#field-callbacks) and the values of the form's enabled, visible fields, nested by state path and decoded into a type:

```rust
use filament_laravel::forms::Form;
use serde::Deserialize;

#[derive(Deserialize)]
struct Settings {
    site_name: String,
    support_email: Option<String>,
}

Form::new("settings")
    .submit_using(|_, settings: Settings| async move {
        // Save `settings`...
        Ok(())
    })
```

> [!WARNING]
> The submitted values come from the browser, so check what the user may change from the request, as [authorizing users](../security/authorizing-users) explains.

Submitting runs the hooks of any changes not yet sent, validates the values and calls the handler, in one request. The form then shows the values that `fill_using()` loads.

An empty text input and an empty select submit `null`, so their fields in the type need an `Option` unless they're required. A disabled or hidden field isn't submitted, so its field in the type needs `#[serde(default)]` or an `Option`. Otherwise, the request fails with a `500`.

### Returning validation errors from the submit handler

Any other error fails the request, such as `laravel::abort(409)`. Return an `InvalidInput` to show messages under fields, by state path, as validation messages do:

```rust
use filament_laravel::forms::Form;
use laravel::validation::InvalidInput;
use serde::Deserialize;

#[derive(Deserialize)]
struct Settings {
    site_name: String,
}

Form::new("settings")
    .submit_using(|_, settings: Settings| async move {
        if settings.site_name == "admin" {
            return Err(InvalidInput::new().with("site_name", "This name is reserved.").into());
        }

        Ok(())
    })
```

### Changing the submit button's label

You may set the label of the submit button using the `submit_label()` method:

```rust
use filament_laravel::forms::Form;

Form::new("settings")
    .submit_label("Save settings")
```

The `submit_label()` method also takes a closure, which works out the label from the form's initial state each time the page renders, such as "Create" or "Save" for a new or an existing record. An expression is evaluated on the server only, as [where expressions are followed](../schemas/expressions#where-expressions-are-followed) explains.

## Setting a field's label

A field's label comes from its name until you set one, so `support_email` is labelled "Support email". You may set another using the `label()` method:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("name")
    .label("Full name")
```

Like every setting of a field, the `label()` method also takes a closure, which works out the label each time the form renders, or an [expression](../schemas/expressions), which the browser follows as the user types:

```rust
use filament_laravel::expression::{state, when};
use filament_laravel::forms::TextInput;

TextInput::new("name")
    .label(when(state("type").is("company"), "Company name", "Full name"))
```

## Adding helper text

You may set the text shown under a field using the `helper_text()` method, which also takes a closure or an [expression](../schemas/expressions). An empty text shows none:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("support_email")
    .helper_text("Customers reply to this address.")
```

## Setting the default value of a field

Fields that hold one value, such as the [text input](text-input#setting-the-default-value) and the [select](select#setting-the-default-value), have a `default()` method, which sets the value the field starts with when the form's fill has none.

## Validating fields

You may require a value using the `required()` method, which also takes a closure or an [expression](../schemas/expressions). A blank value fails:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("site_name")
    .required(true)
```

Each field also validates its own value, such as a text input's `max_length()` or a select's options. Validation runs when the form submits, and each error shows under its field, using the field's label.

## Disabling a field

You may stop the user changing a field's value using the `disabled()` method, which also takes a closure or an [expression](../schemas/expressions):

```rust
use filament_laravel::forms::TextInput;

TextInput::new("site_name")
    .disabled(true)
```

A disabled field keeps its initial value, or its default when the fill has none. It isn't submitted, its hook doesn't run, and a method can't change it.

You may submit a disabled field anyway using the `submitted_when_disabled()` method, which also takes a closure or an expression. The submit handler then receives the value the server has for it, not the browser's, so it isn't validated:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("slug")
    .disabled(true)
    .submitted_when_disabled(true)
```

When a field that isn't disabled shares its [state path](../schemas/overview#state-paths), such as a variant shown in its place, the path holds the browser's value instead, which is validated.

Keep protection callbacks consistent when a protected value resets to its server value. For example, disabling a status field only when its own value is `approved` can alternate between accepting that value and resetting it. Incoming browser state whose protected values do not settle within 32 passes fails with a `422` error on `state`. A cycle introduced by a hook or writing method remains a server error. Avoid these cycles by reading an independent controlling field or authorized server state instead.

## Hiding a field

You may hide a field using the `hidden()` method, or show it using its opposite, the `visible()` method. Both take a fixed value, a closure or an [expression](../schemas/expressions):

```rust
use filament_laravel::expression::state;
use filament_laravel::forms::TextInput;

TextInput::new("company_name")
    .visible(state("type").is("company"))
```

A hidden field isn't validated or submitted, its hook doesn't run, and its methods can't be called. It keeps its place, so it shows there again. A field that an expression hides is still sent to the browser, so hide what the user mustn't see with a fixed value or a closure.

You may submit a hidden field anyway using the `submitted_when_hidden()` method, which also takes a closure or an expression:

```rust
use filament_laravel::expression::state;
use filament_laravel::forms::TextInput;

TextInput::new("company_name")
    .visible(state("type").is("company"))
    .submitted_when_hidden(true)
```

A field hidden by a fixed value or a closure submits its initial value, as a disabled field does, and callbacks read that value too. Only a field that an expression hides keeps the browser's value, since the user can show it again, so that value is validated.

An expression reads a field hidden by a fixed value or a closure as `null`, in the browser and on the server; read its value in a closure instead.

A field that is both hidden and disabled needs both methods. A [repeater](repeater) that opts in submits the fields inside its items too.

## Changing a field's submitted value

You may transform a field's value before the submit handler receives it using the `submit_using()` method, such as to hash a password. It runs only when the form saves, after validation and the field's built-in submitted-value conversion. Calling it again replaces the previous callback:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("password")
    .password()
    .submit_using(|_, value| async move {
        // Hash `value`...
        Ok(value)
    })
```

### Leaving a field out of the submission

You may leave a field out of the values the submit handler receives by passing `false` to the `submitted()` method. It still validates:

```rust
use filament_laravel::forms::TextInput;

TextInput::new("password_confirmation")
    .password()
    .submitted(false)
```

The `submitted()` method also takes a closure or an [expression](../schemas/expressions), such as to keep an empty password from replacing the current one:

```rust
use filament_laravel::expression::state;
use filament_laravel::forms::TextInput;

TextInput::new("password")
    .password()
    .submitted(state("password").is_filled())
```

## Field callbacks

Every closure, whether it works out a [setting](../schemas/expressions) or is a callback such as `fill_using()` or a hook, receives one `Context`, followed only by its own input, such as a search or a method's arguments:

- `context.request()` is the current request, such as to read the logged-in user.
- `context.model()` and `context.record::<Post>()?` expose the nearest [model binding](model-binding) separately from unvalidated state.
- `context.get()`, `context.get_string()` and `context.set()` read and write values relative to the component's container, such as a sibling field's name. Each leading `../` leaves one level, such as a [repeater](repeater) item, and a leading `/` starts from the form.
- `context.state()` is the whole form's state, read and written by absolute state path.
- `context.old()`, in a [hook](live-updates#running-a-hook-when-a-field-changes), is the field's value before the change.

Callbacks run each time the form renders, validates or runs a method, so they see the values the user has now. Callbacks may run several times per request, so keep them free of side effects.

Each callback gets its own copy of the form's state, so what one sets doesn't reach another, except in [hooks](live-updates#running-a-hook-when-a-field-changes), whose changes reach the browser.

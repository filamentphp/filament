---
title: Overview
---

## Introduction

A form holds fields, loads their values, validates them and passes them to your submit handler. Create one with `Form::new()`, passing its [key](../schemas/overview#setting-component-keys), and add it to a page's schema:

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
    Page::new("settings")
        .schema([Form::new("settings")
            .fill_using(|_| load())
            .schema([
                TextInput::new("site_name")
                    .required(true),
                TextInput::new("support_email")
                    .email(),
            ])
            .submit_using(|_, settings: Settings| save(settings))])
}
```

Replace the placeholder `load()` and `save()` functions with your application's storage code. The [quickstart](../introduction/quickstart#loading-and-saving-the-settings) shows a cache-backed settings form.

For native model writes, you may opt into [persistence](persistence) instead of `fill_using()` and `submit_using()`. Each form then creates or updates its own root and mapped owned relationships. [Subjects](subjects) alone remain passive.

## Adding fields

Filament provides these fields:

- [Text input](text-input)
- [Select](select)
- [File upload](file-upload)
- [Repeater](repeater)

You may also build your own [custom fields](custom-fields).

A field's name is its [state path](../schemas/overview#nesting-state) relative to the components around it, and its [key](../schemas/overview#setting-component-keys) unless you set another.

## Filling a form

You may load the form's initial values each time the page renders, such as a record's attributes, using the `fill_using()` method. The callback returns a value that serializes to a JSON object, such as a struct with a field for each form field:

```rust
use filament::forms::Form;
use serde_json::json;

Form::new("settings")
    .fill_using(|_| async move { Ok(json!({ "site_name": "Acme Inc." })) })
```

Fields without a value there use their default. A `null` in the fill, such as an `Option` that's `None`, counts as a value and replaces the default. To use the default, leave the key out, such as with `#[serde(skip_serializing_if = "Option::is_none")]`.

<DynamicSetting language="rust" methods="fill_using()" expressions="none" />

Each field converts its filled value to the type its React component sends back, so a select's integer ID becomes text. Returning a value that isn't an object or `null` fails the request with a `500`.

### Changing a field's filled value

You may transform a loaded value or default using the field's `fill_using()` method. It receives the scoped `Context` and the raw value, before the field normalizes it for the browser:

```rust
use filament::forms::TextInput;
use serde_json::Value;

TextInput::new("slug")
    .fill_using(|_, value| async move {
        Ok(Value::from(value.as_str().unwrap_or_default().trim().to_lowercase()))
    })
```

The callback also runs for defaults introduced later, such as fields in a new repeater item. It doesn't run on browser-submitted values, values written by hooks or old values. A repeater's callback receives its whole loaded list or object before item keys are assigned; its child fields fill from the transformed items. Each callback gets an isolated copy of the form's state, so return the transformed value instead of setting it through the context. Calling `fill_using()` again replaces the previous callback.

<DynamicSetting language="rust" methods="fill_using()" expressions="none" />

Fields fill in schema order. A callback reading a sibling sees its transformed value if that sibling has already filled, otherwise its raw loaded value or no value if it has no loaded value. Place dependencies earlier in the schema, or normalize shared source data in the form's `fill_using()`.

## Submitting a form

<DynamicSetting language="rust" methods="submit_using()" expressions="none" />

You may handle a valid submission using the `submit_using()` method. The handler receives the [`Context`](#field-callbacks) and the values of the form's enabled, visible fields, nested by state path and decoded into a type:

```rust
use filament::forms::Form;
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

In `submit_using()` or `submit_result_using()`, use `context.arguments()` to read the [submit action's arguments](../actions/modals#submitting-another-entry) separately from the validated fields. On a page form or a form submitted independently in a modal, these arguments apply only to the submit handler. They override matching opening arguments without changing the form state. Validate them before use and authorize the requested operation on the server.

If the handler succeeds but reloading or rendering the form returns an error, Filament reports the error on the server and tells the user the save succeeded without returning stale form data. Reload the page before making more changes. Retrying the submission could repeat the write.

Return `Err` for failures in your callbacks. If `fill_using()` or rendering panics after the save, Laravel can return `500` even though the write succeeded. A panic that aborts the process prevents any response. Check whether the change was saved before retrying.

An empty text input or single select submits `null`, so use an `Option` unless the field is required. An empty [multiple select](select#choosing-several-options) submits an empty list, so you can use `Vec<String>`.

Hidden and disabled fields are omitted by default. Use `#[serde(default)]` or an `Option` for a field that may be absent. If the submitted data can't be deserialized into your type, the request fails with a `500`.

### Returning validation errors from the submit handler

Return an `InvalidInput` to show messages under fields by state path. Other errors, such as `laravel::abort(409)`, fail the request:

```rust
use filament::forms::Form;
use laravel::validation::InvalidInput;
use serde::Deserialize;

#[derive(Deserialize)]
struct Settings {
    site_name: String,
}

Form::new("settings")
    .submit_using(|_, settings: Settings| async move {
        if settings.site_name == "admin" {
            return Err(InvalidInput::new()
                .with("site_name", "This name is reserved.")
                .into());
        }

        Ok(())
    })
```

For a [repeater](repeater), use zero-based positions in the list your handler receives. For example, `teams.0.members.1.email` identifies the second member of the first team, even after reordering. For a simple repeater of email addresses, use `emails.0` for the first address. Filament matches those positions to the items in the browser.

Use `0` for the first position, without a sign or extra zeros. If the position is invalid, the repeater wasn't submitted, or its `submit_using()` changed the list, Filament shows the message on the form instead of guessing which item it belongs to. Rules on the fields inside each item still use the field's own state path.

### Changing the submit button's label

You may set the label of the submit button using the `submit_action_label()` method:

```rust
use filament::forms::Form;

Form::new("settings")
    .submit_action_label("Save settings")
```

<DynamicSetting language="rust" methods="submit_action_label()" expressions="server" />

The label reads the form's initial state each time the page renders, such as "Create" or "Save" for a new or an existing record.

## Setting a field's label

A field's label comes from its name until you set one, so `support_email` is labelled "Support email". You may set another using the `label()` method:

```rust
use filament::forms::TextInput;

TextInput::new("name")
    .label("Full name")
```

<DynamicSetting language="rust" methods="label()" expressions="browser" />

For example, change the label by account type:

```rust
use filament::expression::{state, when};
use filament::forms::TextInput;

TextInput::new("name")
    .label(when(state("type").is("company"), "Company name", "Full name"))
```

## Adding helper text

You may set the text shown under a field using the `helper_text()` method. An empty text shows none:

<DynamicSetting language="rust" methods="helper_text()" expressions="browser" />

```rust
use filament::forms::TextInput;

TextInput::new("support_email")
    .helper_text("Customers reply to this address.")
```

## Setting the default value of a field

The [text input](text-input#setting-the-default-value) and the [select](select#setting-the-default-value) have a `default()` method, which sets the value the field starts with when the form's fill has none. To show an existing [file upload](file-upload), fill the form with an authorized application ID.

## Validating fields

You may require a value using the `required()` method. A blank value fails:

<DynamicSetting language="rust" methods="required()" expressions="browser" />

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .required(true)
```

Each field also validates its own value, such as a text input's `max_length()` or a select's options. Validation runs when the form submits, and each error shows under its field, using the field's label.

### Adding validation rules

You may add Laravel validation rules to a field using the `rules()` method. They run on the server after the field's built-in validation passes:

```rust
use filament::forms::TextInput;
use laravel::validation::Rule;

TextInput::new("username")
    .required(true)
    .max_length(20)
    .rules([Rule::alpha_dash()
        .message("Use letters, numbers, dashes or underscores.")])
```

Each field shows its first failure and stops checking further rules. Put inexpensive rules before database rules to avoid unnecessary queries. Blank or `null` values skip non-implicit rules. Use `required()` to require a value and mark the field in the browser. Calling `rules()` again adds to the earlier rules, and `rule()` adds one. Set a rule's message with `.message()`; `:attribute` names the field.

The `rules()` method also takes a closure, which works out the rules from the [`Context`](#field-callbacks) when the form validates. Use one for rules that depend on other fields:

```rust
use filament::Context;
use filament::forms::TextInput;
use laravel::validation::Rule;

TextInput::new("seats")
    .rules(|context: Context| async move {
        Ok(if context.get_string("plan").as_deref() == Some("team") {
            vec![Rule::required()]
        } else {
            Vec::new()
        })
    })
```

<DynamicSetting language="rust" methods="rules()" expressions="none" />

A rule that names another field, such as `Rule::same("email")` or `Rule::required_if("plan", "team")`, or a custom rule that calls `field.get()`, reads it relative to the object holding the field, as `context.get()` does. Inside a [repeater](repeater) item, `Rule::same("email")` reads the item's `email`, not the form's. Rules can't reach a field outside that object, such as with `../`. Read it in a `rules()` closure instead.

Rules read values after each field's built-in conversion, such as an empty text input to `null`, and before any `submit_using()` callback. They include fields left out of the submission with `submitted(false)`. A disabled field or one hidden by a fixed value or closure contributes its protected server value. A field hidden by an expression retains the browser's value. A repeater inside the object holds its items as an object keyed by item key, not as a list.

> [!WARNING]
> Rules see values from the browser. Scope database rules to the records the user may access, and take IDs from the server, as [authorizing users](../security/authorizing-users#validating-with-the-database) explains.

Laravel Rust validates without a request here, so some rules aren't supported:

- Rules that read the request, such as `Rule::current_password()`, a `unique` rule's `ignore_user()` or `ignore_route()`, and filters that read the route, fail the request with a `500`.
- Rules take field names, not wildcard paths such as `members.*.email`. Add rules to the field inside the repeater instead.
- Exclusion rules, such as `exclude_if`, don't exist. Use `submitted()` to leave a field out, and `validated()` to skip its validation.
- Messages aren't translated. Write them in your app's language with `.message()` and `validation_messages()`.

### Changing how messages name a field

You may change how validation messages name the field, without changing its label, using the `validation_attribute()` method. It names the field in its built-in messages and its rules' messages:

<DynamicSetting language="rust" methods="validation_attribute()" expressions="server" />

```rust
use filament::forms::TextInput;

TextInput::new("username")
    .required(true)
    .validation_attribute("login name")
```

An empty username now shows "The login name field is required."

### Changing built-in validation messages

You may replace the messages of a field's built-in validation using the `validation_messages()` method. Key each message by the constraint that fails. `:attribute` in a message names the field, and `:max` gives the limit:

```rust
use filament::forms::TextInput;

TextInput::new("nickname")
    .required(true)
    .max_length(30)
    .validation_messages([
        ("required", "We need your :attribute."),
        ("max_length", "Keep your :attribute to :max characters."),
    ])
```

<DynamicSetting language="rust" methods="validation_messages()" expressions="server" />

Filament's built-in constraints use these keys:

- `required`: a required field is blank.
- `string`: a text input's value isn't text.
- `max_length`: a text input's value is longer than its `max_length()`.
- `email`, `url` and `tel`: a text input's value isn't an email address, a URL or a phone number.
- `numeric` and `integer`: a [numeric or integer input](text-input#accepting-numbers)'s value isn't a number, or isn't a whole number.
- `between`: an integer input's value is beyond what the browser holds exactly, with `:min` and `:max`.
- `significant_digits`: a numeric input's value has more significant digits than the browser holds exactly, with `:max`.
- `min_value` and `max_value`: a number is below its `min_value()`, with `:min`, or above its `max_value()`, with `:max`.
- `step`: a number doesn't land on a `step()`, with `:step` and `:min`, the minimum the steps count from.
- `in`: a select's value isn't one of its options.
- `min_items` and `max_items`: a multiple select holds fewer options than its `min_items()`, with `:min`, or more than its `max_items()`, with `:max`.
- `file`: a file upload has an invalid value or unavailable reference.
- `min_files` and `max_files`: a file upload has too few or too many files, with `:min` or `:max`.
- `dimensions`: an image has an unreadable header or the wrong aspect ratio.
- `list`: a field with items, such as a repeater, doesn't hold a list.

An empty or blank message keeps the default one. These messages don't apply to `rules()`. Set those with each rule's `.message()`.

### Skipping validation of a field that isn't submitted

A field with `submitted(false)` still validates. You may skip all its validation, built-in and `rules()`, by passing `false` to the `validated()` method:

<DynamicSetting language="rust" methods="validated()" expressions="server" />

```rust
use filament::forms::TextInput;
use laravel::validation::Rule;

TextInput::new("token")
    .submitted(false)
    .validated(false)
    .rules([Rule::min_length(10)])
```

`validated(false)` can't skip validation of a submitted browser value. [Disabled](#disabling-a-field) and [hidden](#hiding-a-field) fields skip validation by default. If you opt into submitting them, Filament validates browser values but normally skips protected server values. [File uploads](file-upload) also validate submitted server values because access can change. A repeater that skips validation skips the fields inside its items too.

## Disabling a field

You may stop the user changing a field's value using the `disabled()` method:

<DynamicSetting language="rust" methods="disabled()" expressions="browser" />

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .disabled(true)
```

A disabled field keeps its initial value, or its default when the fill has none. It isn't submitted, its hook doesn't run, and a method can't change it.

You may submit a disabled field anyway using the `submitted_when_disabled()` method. The submit handler then receives the value the server has for it, not the browser's:

<DynamicSetting language="rust" methods="submitted_when_disabled()" expressions="server" />

```rust
use filament::forms::TextInput;

TextInput::new("slug")
    .disabled(true)
    .submitted_when_disabled(true)
```

When a field that isn't disabled shares its [state path](../schemas/overview#nesting-state), such as a variant shown in its place, the path holds the browser's value instead, which is validated.

Avoid disabling a field based on its own value: restoring its protected server value can reverse that decision and create a cycle. Read an independent controlling field or authorized server state instead. Browser state that does not settle within 32 passes fails with a `422` error on `state`; a cycle introduced by a hook or writing method is a server error.

## Hiding a field

You may hide a field using the `hidden()` method, or show it using its opposite, the `visible()` method:

<DynamicSetting language="rust" methods="hidden() visible()" expressions="browser" />

```rust
use filament::expression::state;
use filament::forms::TextInput;

TextInput::new("company_name")
    .visible(state("type").is("company"))
```

A hidden field isn't validated or submitted, its hook doesn't run, and its methods can't be called. It keeps its place, so it shows there again. A field that an expression hides is still sent to the browser, so hide what the user mustn't see with a fixed value or a closure.

You may submit a hidden field anyway using the `submitted_when_hidden()` method:

<DynamicSetting language="rust" methods="submitted_when_hidden()" expressions="server" />

```rust
use filament::expression::state;
use filament::forms::TextInput;

TextInput::new("company_name")
    .visible(state("type").is("company"))
    .submitted_when_hidden(true)
```

A field hidden by a fixed value or a closure submits its initial value, as a disabled field does. Hooks and submit handlers see the restored protected values after protection settles. Only a field that an expression hides keeps the browser's value, since the user can show it again, so that value is validated.

> [!WARNING]
> Schema, visibility, disabled-state, default and options callbacks can temporarily read browser-supplied values for protected fields before Filament restores them. Keep these callbacks free of side effects: Filament cannot undo work they perform. Hooks and submit handlers receive the settled protected values. Base access decisions on authorized subjects and the request, never on form state alone.

An expression reads a field hidden by a fixed value or a closure as `null`, in the browser and on the server; read its value in a closure instead.

A field that is both hidden and disabled needs both methods. A [repeater](repeater) that opts in submits the fields inside its items too.

## Changing a field's submitted value

<DynamicSetting language="rust" methods="submit_using()" expressions="none" />

You may transform a field's value before the submit handler receives it using the `submit_using()` method, such as to hash a password. It runs only when the form saves, after validation and the field's built-in submitted-value conversion. Calling it again replaces the previous callback:

```rust
use filament::forms::TextInput;
use laravel::hash;

TextInput::new("password")
    .password()
    .required(true)
    .submit_using(|_, value| async move {
        let password = value.as_str().unwrap_or_default();
        let password_hash = hash::make(password).await?;

        Ok(password_hash.into_string().into())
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

<DynamicSetting language="rust" methods="submitted()" expressions="server" />

For example, keep an empty password from replacing the current one:

```rust
use filament::expression::state;
use filament::forms::TextInput;

TextInput::new("password")
    .password()
    .submitted(state("password").is_filled())
```

## Adding extra HTML attributes to the input element of a field

You may pass extra HTML attributes to the field's input element using the `extra_input_attributes()` method. The input's own attributes win, except `class`, which joins them, and event handler attributes are ignored:

```rust
use filament::forms::TextInput;

TextInput::new("categories")
    .extra_input_attributes([("width", "200")])
```

Calling `extra_input_attributes()` again replaces the previous attributes. Use `merge_extra_input_attributes()` to add to them instead.

<DynamicSetting language="rust" methods="extra_input_attributes()" expressions="none" />

## Field callbacks

Every closure, whether it works out a [setting](../schemas/expressions) or is a callback such as `fill_using()` or a hook, receives one `Context`, followed only by its own input, such as a search or a method's arguments:

- `context.request()` is the current request, such as to read the logged-in user.
- `context.subject_type()` and `context.subject::<Post>()?` expose the nearest [subject](subjects) separately from unvalidated state.
- `context.get()`, `context.get_string()` and `context.set()` read and write values relative to the component's container, such as a sibling field's name. Each leading `../` leaves one level, such as a [repeater](repeater) item, and a leading `/` starts from the form.
- `context.state()` is the whole form's state, read and written by absolute state path.
- `context.old()`, in a [hook](live-updates#running-a-hook-when-a-field-changes), is the field's value before the change.

Callbacks run each time the form renders, validates or runs a method, so they see the values the user has now. Callbacks may run several times per request, so keep them free of side effects.

Each callback gets its own copy of the form's state, so what one sets doesn't reach another, except in [hooks](live-updates#running-a-hook-when-a-field-changes), whose changes reach the browser.

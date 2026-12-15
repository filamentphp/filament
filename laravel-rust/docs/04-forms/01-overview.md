---
title: Overview
---

## Introduction

A form holds fields, loads their values, validates them and passes them to your submit handler. Create one with `Form::new()`, passing its [key](../schemas/overview#setting-component-keys), and add it to a page's schema:

```rust
use filament::forms::{Form, TextInput};
use filament::{Context, Page};
use laravel::OrAbort;
use serde::{Deserialize, Serialize};

use crate::models::User;

#[derive(Deserialize, Serialize)]
struct Profile {
    email: String,
}

Page::new("settings")
    .content([Form::new("settings")
        .fill_using(|context: Context| async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;

            Ok(Profile { email: user.email })
        })
        .schema([TextInput::new("email")
            .email()
            .required(true)])
        .submit_using(|context: Context, profile: Profile| async move {
            let mut user = context.request().user::<User>().await?.or_abort(401)?;
            user.update().email(profile.email).await?;

            Ok(())
        })])
```

To load and save a model instead, use [persistence](persistence). To give callbacks a record without saving it, bind a [subject](subjects).

## Adding fields

Filament provides these fields:

- [Text input](text-input)
- [Select](select)
- [File upload](file-upload)
- [Repeater](repeater)

You may also build your own [custom fields](custom-fields).

A field's name is its [state path](../schemas/overview#nesting-state) relative to the components around it, and its [key](../schemas/overview#setting-component-keys) unless you set another.

## Filling a form

You may load the form's initial values each time the page renders, such as a record's attributes, using the `fill_using()` method. The callback returns a value that serializes to an object nested by state path, such as a struct, or `null`:

```rust
use filament::forms::Form;
use serde_json::json;

Form::new("settings")
    .fill_using(|_| async move { Ok(json!({ "site_name": "Acme Inc." })) })
```

Fields without a value there use their [default](#setting-the-default-value-of-a-field). A `null` in the fill, such as an `Option` that's `None`, counts as a value and replaces the default. To use the default, leave the key out, such as with `#[serde(skip_serializing_if = "Option::is_none")]`.

<DynamicSetting language="rust" methods="fill_using()" expressions="none" />

Each field converts its filled value to the type its React component sends back, so a text input's integer becomes text. When a dynamic section adds a field, [persistence](persistence#mapping-allowed-attributes) checks the record for a stored value before using the default.

### Changing a field's filled value

You may transform a loaded value or default using the field's `fill_using()` method. It receives the `Context` and the raw value, before the field normalizes it for the browser:

```rust
use filament::forms::TextInput;
use serde_json::Value;

TextInput::new("slug")
    .fill_using(|_, value| async move {
        Ok(Value::from(value.as_str().unwrap_or_default().trim().to_lowercase()))
    })
```

It also runs for defaults filled later, such as the fields of a new repeater item, but not for values from the browser or hooks. Return the transformed value instead of setting it.

<DynamicSetting language="rust" methods="fill_using()" expressions="none" />

Fields fill in schema order, so a callback that reads a sibling sees its transformed value only if the sibling comes first.

## Submitting a form

<DynamicSetting language="rust" methods="submit_using()" expressions="none" />

You may handle a valid submission using the `submit_using()` method. The handler receives the `Context` and the values of the form's enabled, visible fields, nested by state path and decoded into your type:

```rust
use filament::forms::Form;
use serde::Deserialize;

#[derive(Deserialize)]
struct Settings {
    site_name: String,
}

Form::new("settings")
    .submit_using(|_, settings: Settings| async move {
        // Save `settings`...
        Ok(())
    })
```

> [!WARNING]
> The submitted values come from the browser, so check what the user may change from the request, as [authorizing users](../security/authorizing-users) explains.

Submitting runs the hooks of any changes not yet sent, validates the values and calls the handler. The form then shows the values that `fill_using()` loads.

An empty text input or single select submits `null`, and an empty [multiple select](select#multi-select) submits an empty list. Decode them into an `Option` and a `Vec`, and use `#[serde(default)]` or an `Option` for a field that can be hidden or disabled; values that don't fit your type fail the request with a `500`.

You may read the [submit action's arguments](../actions/modals#customizing-the-footer), which come from the browser, with `context.arguments()`.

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

For a [repeater](repeater), use positions in the list your handler receives, starting at `0`. For example, `teams.0.members.1.email` is the second member of the first team.

### Changing the submit button's label

You may set the label of the submit button using the `submit_action_label()` method:

```rust
use filament::forms::Form;

Form::new("settings")
    .submit_action_label("Save settings")
```

<DynamicSetting language="rust" methods="submit_action_label()" expressions="server" />

The label reads the form's initial state each time the page renders, such as "Create" or "Save" for a new or an existing record. Pass empty text to hide the button when a [modal footer](../actions/modals#customizing-the-footer) submits the form instead.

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

### Hiding a field's label

You may hide a field's label using the `hidden_label()` method. Screen readers still read it, so keep a meaningful label instead of setting an empty one:

```rust
use filament::forms::TextInput;

TextInput::new("name")
    .hidden_label(true)
```

<DynamicSetting language="rust" methods="hidden_label()" expressions="browser" />

### Displaying a field's label inline

You may show a field's label beside its content instead of above it using the `inline_label()` method:

```rust
use filament::forms::TextInput;

TextInput::new("name")
    .inline_label(true)
```

<DynamicSetting language="rust" methods="inline_label()" expressions="browser" />

To show every label in a schema inline, call `inline_label()` on the schema. A field can opt out with `inline_label(false)`:

```rust
use filament::Schema;
use filament::forms::{Form, TextInput};

Form::new("settings")
    .schema(
        Schema::new([
            TextInput::new("site_name"),
            TextInput::new("support_email")
                .inline_label(false),
        ])
        .inline_label(true),
    )
```

## Adding a hint to a field

You may show a hint beside a field's label using the `hint()` method:

```rust
use filament::forms::TextInput;

TextInput::new("password")
    .hint("At least 12 characters")
```

<DynamicSetting language="rust" methods="hint() hint_icon() hint_icon_tooltip() hint_color()" expressions="browser" />

You may add an icon with `hint_icon()` and its tooltip with `hint_icon_tooltip()`, and change the color of the hint and its icon with `hint_color()`:

```rust
use filament::forms::TextInput;
use filament::{Color, Heroicon};

TextInput::new("password")
    .hint("At least 12 characters")
    .hint_icon(Heroicon::InformationCircle)
    .hint_icon_tooltip("Use a passphrase you don't use anywhere else.")
    .hint_color(Color::Warning)
```

You may add [actions](../actions/overview) to the hint using the `hint_action()` method. Each call adds another action, and `hint_actions()` adds several:

```rust
use filament::actions::Action;
use filament::forms::TextInput;

TextInput::new("slug")
    .hint_action(Action::new("generate"))
```

## Adding helper text

You may set the text shown under a field using the `helper_text()` method. Pass empty text to show none:

<DynamicSetting language="rust" methods="helper_text()" expressions="browser" />

```rust
use filament::forms::TextInput;

TextInput::new("support_email")
    .helper_text("Customers reply to this address.")
```

## Setting the default value of a field

You may set the value a field starts with when the form's fill has none using the `default()` method:

<DynamicSetting language="rust" methods="default()" expressions="server" />

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .default("Acme Inc.")
```

Text inputs and selects take a typed value, such as text. Other fields take any value their state holds. A [repeater](repeater) takes a list of items, whose fields fill in their own defaults, and starts with one empty item until you set another count using `default_items()`.

To show an existing [file upload](file-upload), fill the form with an authorized application ID.

## Validating fields

You may require a value using the `required()` method. A blank value fails:

<DynamicSetting language="rust" methods="required()" expressions="browser" />

```rust
use filament::forms::TextInput;

TextInput::new("site_name")
    .required(true)
```

Each field also validates its own value, such as a text input's `max_length()` or a select's options. Validation runs when the form submits, and each error shows under its field, using the field's label.

The [validation](validation) page lists every validation rule method, such as `one_of()`, `unique()` and `required_if()`.

### Marking a field as required

Required fields show an asterisk after their label. You may hide it, or show it on a field that isn't required, using the `mark_as_required()` method. It doesn't change validation:

```rust
use filament::forms::TextInput;

TextInput::new("name")
    .required(true)
    .mark_as_required(false)
```

<DynamicSetting language="rust" methods="mark_as_required()" expressions="browser" />

### Adding validation rules

You may add Laravel validation rules to a field using the `rules()` method. Pass a list of `laravel::validation::Rule` values:

```rust
use filament::forms::TextInput;
use laravel::validation::Rule;

TextInput::new("username")
    .required(true)
    .max_length(20)
    .rules([Rule::alpha_dash()])
```

Each field shows its first failure and stops checking further rules. Put inexpensive rules before database rules to avoid unnecessary queries. Calling `rules()` again adds to the earlier rules, and `rule()` adds one. Neither takes a condition, so return conditional rules from a closure.

The `rules()` method also takes a closure, which works out the rules when the form validates. Use one for rules that depend on other fields:

```rust
use filament::Context;
use filament::forms::TextInput;
use laravel::validation::Rule;

TextInput::new("seats")
    .rules(|context: Context| async move {
        Ok(if context.get("plan") == "team" {
            vec![Rule::required()]
        } else {
            Vec::new()
        })
    })
```

<DynamicSetting language="rust" methods="rules()" expressions="none" />

A rule that names another field, such as `Rule::same("email")` or `Rule::required_if("plan", "team")`, reads it relative to the object holding the field, as `context.get()` does. Inside a [repeater](repeater) item, `Rule::same("email")` reads the item's `email`, not the form's. Rules can't reach a field outside that object, such as with `../`. Read it with `context.get()` in a `rules()` closure instead.

Rules read values after each field's built-in conversion, such as an empty text input to `null`, and before any `submit_using()` callback. They include fields left out of the submission with `submitted(false)`. A disabled field or one hidden by a fixed value or closure contributes its protected server value. A field hidden by an expression retains the browser's value. A repeater inside the object holds its items as an object keyed by item key, not as a list.

> [!WARNING]
> Rules see values from the browser. Scope database rules such as `exists()` and `unique()` to the records the user may access, as [authorizing users](../security/authorizing-users#validating-with-the-database) explains.

Laravel Rust has no exclusion rules, such as `exclude_if`. Use `submitted()` to leave a field out of the submission.

### Changing how messages name a field

You may change how validation messages name the field, without changing its label, using the `validation_attribute()` method. It names the field in its built-in messages and its rules' messages:

<DynamicSetting language="rust" methods="validation_attribute()" expressions="server" />

```rust
use filament::forms::TextInput;

TextInput::new("username")
    .required(true)
    .validation_attribute("login name")
```

An empty username now shows "The login name field is required." Pass empty text to name the field by its label again.

### Changing built-in validation messages

You may replace the messages of a field's validation using the `validation_messages()` method. Key each message by the constraint that fails, such as `required`, `max` or `in`. `:attribute` in a message names the field, and `:max` gives the limit:

```rust
use filament::forms::TextInput;

TextInput::new("nickname")
    .required(true)
    .max_length(30)
    .validation_messages([
        ("required", "We need your :attribute."),
        ("max", "Keep your :attribute to :max characters."),
    ])
```

<DynamicSetting language="rust" methods="validation_messages()" expressions="server" />

These messages also apply to the validation shortcuts, by rule name, such as `same` or `unique`. They don't apply to the rules you add with `rules()`; set those with each rule's `.message()`. Calling `validation_messages()` again replaces the previous messages.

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

Don't disable a field based on its own value, since restoring its server value can reverse the decision. Read another field or the request instead.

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

A field hidden by a fixed value or a closure submits the value the server has for it, as a disabled field does. A field that an expression hides submits the browser's value, which is validated. A field that is both hidden and disabled needs both methods, and a [repeater](repeater) that opts in submits the fields inside its items too.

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

## Autofocusing a field when the page loads

You may focus a field when its page loads using the `autofocus()` method. Typically, you should autofocus only the first significant field on a page:

```rust
use filament::forms::TextInput;

TextInput::new("name")
    .autofocus(true)
```

<DynamicSetting language="rust" methods="autofocus()" expressions="none" />

## Adding extra content to a field

Fields have slots where you may add text, [schema components](../schemas/overview) and [actions](../actions/overview):

- `above_label()`
- `before_label()`
- `after_label()`
- `below_label()`
- `above_content()`
- `before_content()`
- `after_content()`
- `below_content()`
- `above_error_message()`
- `below_error_message()`

Pass text, a component, or an array of components:

```rust
use filament::actions::Action;
use filament::forms::TextInput;
use filament::schemas::{Component, Text};

TextInput::new("name")
    .below_content([
        Component::from(Text::new("This is the user's full name.")),
        Action::new("generate").into(),
    ])
```

<DynamicSetting language="rust" methods="above_label() below_content()" expressions="none" />

Each slot has a remover named after it, such as `without_after_label()`, which removes it.

The `above_error_message()` and `below_error_message()` slots show only while the field has a validation error. With an [inline label](#displaying-a-fields-label-inline), `below_label()` sits under the label, and `above_content()` sits above the input.

## Adding extra HTML attributes to a field

You may pass extra HTML attributes to the field's outer element using the `extra_attributes()` method, such as a text input's wrapper around its input. A component's own attributes win, except `class`, which joins them, and event handler attributes are ignored:

```rust
use filament::forms::TextInput;

TextInput::new("name")
    .extra_attributes([("title", "Text input")])
```

A value may be text, a number, `true` for an attribute without a value, or `false` or `null` to leave it out. Pass a `json!` object when the values mix types:

```rust
use filament::forms::TextInput;
use serde_json::json;

TextInput::new("name")
    .extra_attributes(json!({ "title": "Text input", "data-tracked": true }))
```

Calling `extra_attributes()` again replaces the previous attributes. Use `merge_extra_attributes()` to add to them instead.

<DynamicSetting language="rust" methods="extra_attributes()" expressions="none" />

### Adding extra HTML attributes to the input element of a field

You may pass extra HTML attributes to the field's input element using the `extra_input_attributes()` method:

```rust
use filament::forms::TextInput;

TextInput::new("categories")
    .extra_input_attributes([("width", 200)])
```

<DynamicSetting language="rust" methods="extra_input_attributes()" expressions="none" />

### Adding extra HTML attributes to the field wrapper

You may pass extra HTML attributes to the wrapper around the field's label and content using the `extra_field_wrapper_attributes()` method:

```rust
use filament::forms::TextInput;

TextInput::new("categories")
    .extra_field_wrapper_attributes([("class", "components-locked")])
```

<DynamicSetting language="rust" methods="extra_field_wrapper_attributes()" expressions="none" />

Both methods have a merging variant, `merge_extra_input_attributes()` and `merge_extra_field_wrapper_attributes()`, as `extra_attributes()` does.

## Field callbacks

Every closure, whether it works out a [setting](../schemas/expressions) or is a callback such as `fill_using()` or a hook, receives one `Context`, followed only by its own input, such as the value a field's `fill_using()` transforms. The `Context` gives:

- `context.request()`, the current request, such as to read the signed-in user with `user::<User>()`.
- `context.subject_type()`, `context.subject::<Post>()?` and `context.parent_subject::<Post>()?`, which expose the nearest [subject](subjects) separately from unvalidated state.
- `context.get()`, `context.get_string()` and `context.set()`, which read and write values relative to the component's container, such as a sibling field's name. Each leading `../` leaves one level, such as a [repeater](repeater) item, and a leading `/` starts from the form.
- `context.state()`, the whole form's state, read and written by absolute state path.
- `context.old()`, in a [hook](live-updates#running-a-hook-when-a-field-changes), the field's value before the change.

Read other services as you would anywhere else in your application.

```rust
use filament::Context;
use filament::forms::TextInput;

TextInput::new("slug")
    .helper_text(|context: Context| async move {
        Ok(format!("Address: /{}", context.get_string("slug").unwrap_or_default()))
    })
```

Callbacks may run several times per request, so keep them free of side effects. Only [hooks](live-updates#running-a-hook-when-a-field-changes) and component methods change the form's state; other callbacks get their own copy of it.

---
title: Expressions
---

## Introduction

Each setting's method takes one of three forms:

- A fixed value, such as `label("Full name")` or `required(true)`.
- A closure, `|context: Context| async move { Ok(value) }`, which the server runs each time the form renders, validates and submits. It reads the request and the form's state through the [`Context`](../forms/overview#field-callbacks). The setter accepts several forms, so the closure's argument needs its type, `Context`.
- An expression, a `filament_laravel::expr::Expr`, built from the form's state, which both the server and the browser evaluate.

The browser follows an expression as the user types, without a request. The server applies the same rule each time it renders, validates and submits, so the two agree. Here the contact field's label, input type and requirement follow the "Contact by" select, and the "Agency" section shows once the agency is filled in:

```rust
use filament_laravel::expr::{case, state, switch, when};
use filament_laravel::forms::{InputType, Select, TextInput};
use filament_laravel::schema::{Component, Section};

Section::new("Contact").schema([
    Component::from(
        Select::new("contact_by")
            .label("Contact by")
            .options([("email", "Email"), ("phone", "Phone")])
            .default("email"),
    ),
    Component::from(
        TextInput::new("contact")
            .label(when(state("contact_by").eq("phone"), "Phone number", "Email address"))
            .input_type(switch(state("contact_by"), InputType::Email, [case("phone", InputType::Tel)]))
            .required(state("contact_by").filled()),
    ),
    Component::from(TextInput::new("agency").helper_text("Fill in to add its contact.")),
    Component::from(
        Section::new("Agency")
            .visible(state("agency").filled())
            .schema([TextInput::new("agency_contact").required(true)]),
    ),
])
```

None of these fields needs to be [live](../forms/live-updates). The browser updates the label, the input type, the required marker and the section on its own. The server validates `agency_contact` only while the section is visible.

Use an expression when the setting depends only on the form's values. Use a closure when it needs anything else, such as the request, the user's permissions, the database or the time. Make the fields a closure reads [`live()`](../forms/live-updates), so the form renders again when they change.

> [!WARNING]
> Everything written into an expression reaches the browser: every `when()` branch, every `switch()` case and every `value()` operand. Never put secrets, or values only some users may see, in one. A component that an expression hides is still sent to the browser too, and the form's state an expression reads comes from the browser, so never protect a value with an expression, as [authorizing users](../security/authorizing-users) explains.

## Building expressions

You may read a value from the form's state with `state()`, passing a state path relative to the component's container. It reads the path as `context.get()` does. Each leading `../` leaves one level, such as a [repeater](../forms/repeater) item, and a leading `/` starts from the form. A repeater's value reads as the list of its item keys.

Read fields' values with `state()`. A path that holds no field, such as the state path of a section around some fields, reads as an object on the server but as `null` in the browser.

An expression reads only the form's state and the values written into it. You may write in a value the server worked out with `value()`, such as one that a [`schema_using()`](overview#working-out-components-from-the-forms-state) callback read from the request. The value must serialize to JSON.

Each of these compares a value and returns an `Expr<bool>`:

- `eq(value)` holds when the value is the same JSON, without converting between types, so `"1"` doesn't equal `1`. Numbers compare by value, so `1` equals `1.0`.
- `eq_state(path)` holds when the value equals the one at another state path.
- `one_of(values)` holds when the value equals one of them. For a list, such as a multiple select's, it holds when the list holds one of them.
- `gt(number)` and `lt(number)` hold when the value is a number greater or less than `number`, an `f64` such as `17.0`. Text written as a number counts too, such as a text input's `"12.5"`. Anything else is never greater or less.
- `filled()` holds when the value isn't blank, and `blank()` when it is. `null`, text of only whitespace, and an empty list or object are blank, as for a required field.
- `is_true()` holds when the value is `true`.

You may combine expressions with `!`, with `all()`, which holds when every expression does, and with `any()`, which holds when at least one does:

```rust
use filament_laravel::expr::{all, state};
use filament_laravel::forms::TextInput;

TextInput::new("vat_number")
    .visible(all([
        state("billing_type").eq("company"),
        !state("country").one_of(["fr", "gb"]),
    ]))
```

### Working out other values

You may work out a value other than a `bool` with `when()`, which returns its second argument while its first holds, and its third otherwise. You may also use `switch()`, which returns the value of the first `case()` whose value equals the subject, as `eq()` compares them. When none does, it returns the default it takes after the subject. The values must have the same type:

```rust
use filament_laravel::expr::{case, state, switch};
use filament_laravel::forms::TextInput;

TextInput::new("contact")
    .placeholder(switch(state("contact_by"), "", [
        case("email", "you@example.com"),
        case("phone", "+44 20 7946 0000"),
    ]))
```

## Where expressions are followed

The browser follows expressions on the settings a component sends it, as the user types:

- A field's label, helper text, and whether it's required, disabled or hidden.
- A section's heading and description, and whether it's hidden or disabled.
- A text's content.
- A [text input](../forms/text-input)'s type, placeholder, prefix, suffix and maximum length.
- A [select](../forms/select)'s options, placeholder, and whether it's searchable or multiple.
- A [repeater](../forms/repeater)'s add button label.
- The props a [custom field](../forms/custom-fields#adding-settings) or [custom component](custom-components#following-expressions) sends with `Props::prop()`.

Other settings evaluate an expression on the server only, each time it needs them, from the state it has: a field's default value, whether a field is submitted, also while it's hidden or disabled, a form's submit button label, and the keys a field [renders again](../forms/live-updates#rendering-only-some-components-again), including whether it renders only itself.

A [form](../forms/overview) inside a section that an expression disables doesn't follow that expression in the browser, since its fields only read its own values. The server still disables it and refuses its submit, so the user sees the change once the page renders again. Disable it with a closure, or put the expression on the inner form's fields.

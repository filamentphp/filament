---
title: Expressions
---

## Introduction

Each configuration method documents which of these forms it accepts:

- A fixed value, such as `label("Full name")` or `required(true)`.
- A closure, `|context: Context| async move { Ok(value) }`, which the server runs when it needs the setting. It reads the request and the form's state through the [`Context`](../forms/overview#field-callbacks). Include the argument's `Context` type when a setter accepts several forms.
- An expression, a `filament::expression::Expression`, built from the form's state. The server evaluates it when needed; settings that send the rule to the browser also update without a request.

Here the contact field's label, input type and requirement follow the "Contact by" select in the browser, and the "Agency" section shows once the agency is filled in. The server applies the same rules when it needs these settings:

```rust
use filament::expression::{case, state, switch, when};
use filament::forms::{InputType, Select, TextInput};
use filament::schemas::{Component, Section};

Section::new("Contact")
    .schema([
        Component::from(
            Select::new("contact_by")
                .label("Contact by")
                .default("email")
                .options([("email", "Email"), ("phone", "Phone")]),
        ),
        Component::from(
            TextInput::new("contact")
                .label(when(state("contact_by").is("phone"), "Phone number", "Email address"))
                .input_type(switch(state("contact_by"), InputType::Email, [case("phone", InputType::Tel)]))
                .required(state("contact_by").is_filled()),
        ),
        Component::from(
            TextInput::new("agency")
                .helper_text("Fill in to add its contact."),
        ),
        Component::from(
            Section::new("Agency")
                .visible(state("agency").is_filled())
                .schema([TextInput::new("agency_contact")
                    .required(true)]),
        ),
    ])
```

None of these fields needs to be [live](../forms/live-updates). The browser updates the label, the input type, the required marker and the section on its own. The server validates `agency_contact` only while the section is visible.

Use an expression when the setting depends only on the form's values. Use a closure when it needs anything else, such as the request, the user's permissions, the database or the time. Make the fields a closure reads [`live()`](../forms/live-updates), so the form renders again when they change.

> [!WARNING]
> When a setting sends an expression to the browser, every `when()` branch, every `switch()` case and every `value()` operand reaches it. Never put secrets, or values only some users may see, in browser expressions. A component that an expression hides is still sent to the browser too, and the form's state an expression reads comes from the browser, so never protect a value with an expression, as [authorizing users](../security/authorizing-users) explains.

## Building expressions

You may read a value from the form's state with `state()`, passing a state path relative to the component's container. It reads the path as `context.get()` does. Each leading `../` leaves one level, such as a [repeater](../forms/repeater) item, and a leading `/` starts from the form. A repeater's value reads as the list of its item keys.

Expressions read declared field paths and the exact identity selector path of each rendered item. For example, inside a repeater with `record_identity(true)`, `state("_record").is_filled()` tests whether the item carries a record selector. This selector is untrusted, not permission to access the record. Container paths and undeclared paths within field values read as `null` on both server and browser. A server-hidden field also reads as `null` unless a non-server-hidden field shares its path.

An expression reads only the form's state and the values written into it. You may write in a value the server worked out with `value()`, such as one that a [`schema()`](overview#working-out-components-from-the-forms-state) callback read from the request. The value must serialize to JSON.

Each of these compares a value and returns an `Expression<bool>`:

- `is(value)` holds when the value is the same JSON, without converting between types, so `"1"` doesn't equal `1`. Numbers compare by value, so `1` equals `1.0`. Pass a literal value or another operand, such as `state("password").is(state("password_confirmation"))` or `state("plan").is(value("pro"))`. Completed expressions are not comparison arguments and fail to compile.
- `is_not(value)` is the opposite of `is(value)`, taking a literal value or another operand too.
- `is_in(values)` holds when the value equals one of them. For a list, such as a multiple select's, it holds when the list holds one of them. `is_not_in(values)` is its opposite: for a list, none of its items may equal any of the values.
- `is_greater_than(number)` and `is_less_than(number)` hold when the value is a number greater or less than `number`, an `f64` such as `17.0`. Text written as a number counts too, such as a text input's `"12.5"`. Anything else is never greater or less.
- `is_filled()` holds when the value isn't blank, and `is_blank()` when it is. `null`, text of only whitespace, and an empty list or object are blank, as for a required field.
- `is_true()` holds when the value is `true`.

You may combine completed expressions with `and()` and `or()`. Calls group from left to right: `first.or(second).and(third)` means `(first OR second) AND third`, not `first OR (second AND third)`. Each method takes an `Expression<bool>` and returns an `Expression<bool>`. Like `!`, they accept a receiver of any result type, but only the boolean `true` counts as true; a nonempty string or a nonzero number does not.

Use `all()` for an explicit group that holds when every expression does, and `any()` for one that holds when at least one does. Negate an expression with `!`:

```rust
use filament::expression::{any, state};
use filament::forms::TextInput;

TextInput::new("vat_number")
    .visible(
        state("billing_type")
            .is("company")
            .and(state("country").is_not_in(["fr", "gb"]))
            .and(any([
                state("tax_registered").is_true(),
                !state("tax_reference").is_blank(),
            ])),
    )
```

### Working out other values

You may work out a value other than a `bool` with `when()`, which returns its second argument while its first holds, and its third otherwise. You may also use `switch()`, which returns the value of the first `case()` whose value equals the subject, as `is()` compares them. When none does, it returns the default it takes after the subject. Result branches must be literal values of the same type that serialize to JSON, not operands or nested expressions:

```rust
use filament::expression::{case, state, switch};
use filament::forms::TextInput;

TextInput::new("contact")
    .placeholder(switch(state("contact_by"), "", [
        case("email", "you@example.com"),
        case("phone", "+44 20 7946 0000"),
    ]))
```

## Following expressions in the browser

The browser follows an expression only when the component sends the rule with its props, using `Props::prop()`, as the [custom component guide](custom-components#following-expressions) explains. A server closure sends its resolved result, not executable Rust. Fields read by a closure need [live updates](../forms/live-updates) when their changes should trigger a new server result.

Some settings accept expressions but evaluate them only on the server, at the point the setting is needed. A field default, for example, supplies a value when filling; it does not keep overwriting the user's edits. Server-only evaluation still uses the same state as the browser: server-hidden fields read as `null`. Use a closure when you need protected values or server services.

The note beside each method states whether expressions update in the browser, run only on the server, or are unsupported. The last call to a setter replaces its previous value, closure or expression.

A [form](../forms/overview) inside a section that an expression disables doesn't follow that expression in the browser, since its fields only read its own values. The server still disables it and refuses its submit, so the user sees the change once the page renders again. Disable it with a closure, or put the expression on the inner form's fields.

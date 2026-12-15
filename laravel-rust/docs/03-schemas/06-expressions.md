---
title: Expressions
---

## Introduction

An `Expression` is a rule over form state. Settings that support it follow it in the browser as the user types, without a request, and the server evaluates the same rule:

```rust
use filament::expression::state;
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Support")
    .schema([
        TextInput::new("email")
            .email(),
        TextInput::new("phone")
            .tel()
            .required(true)
            .visible(state("email").is_blank()),
    ])
```

The phone field appears when the email is blank, without `live()`, and the server validates it only while it's visible. For a setting that needs the request, permissions, database or time, use a closure that reads the [`Context`](../forms/overview#field-callbacks), and make the fields it reads [live](../forms/live-updates).

> [!WARNING]
> The browser receives every value in an expression, including branches that aren't selected, and every component an expression hides, with everything inside it. Never put secrets in an expression or use one to authorize access, as [authorizing users](../security/authorizing-users) explains.

## Building expressions

`state("path")`, from `filament::expression`, reads a field's value relative to the component's container, like `context.get()`, where each leading `../` leaves one level and a leading `/` starts at the form. A field hidden by a fixed value or a closure reads as `null`.

In a repeater item with `record_identity(true)` or a `relationship()`, `state("_record").is_filled()` tells an existing record from a new item. The browser can change it, so never use it to authorize access.

`state()` and `value(value)`, which holds a literal value, are operands. Compare them to build an expression:

- `is(value)` compares without converting types, so `"1"` differs from `1`. Pass another operand to compare fields: `state("email").is(state("email_confirmation"))`.
- `is_not(value)` is the opposite of `is()`.
- `is_in(["email", "phone"])` checks that the value is one of a list of literal values. `is_not_in()` is its opposite.
- `is_greater_than(10.0)` and `is_less_than(10.0)` compare numbers, including decimal text such as `"12.5"`. They take an `f64`.
- `is_filled()` and `is_blank()` check for `null`, whitespace-only text and empty lists. Zero and `false` count as filled.
- `is_true()` checks for `true`.
- The `!` operator negates an expression.

Combine expressions with `and()` and `or()`, or use `all([...])` and `any([...])` for a group:

```rust
use filament::expression::state;
use filament::forms::TextInput;

TextInput::new("vat_number")
    .visible(
        state("billing_type")
            .is("company")
            .and(state("country").is_not_in(["fr", "gb"])),
    )
```

Chains group from left to right: `first.or(second).and(third)` means `(first OR second) AND third`. Write `first.or(second.and(third))` to group the last two.

### Working out other values

`when(condition, then, otherwise)` picks one of two literal values. `switch(subject, otherwise, cases)` picks the result of the first matching `case(value, result)`, or the fallback. Every result must be a literal value of the type the setting expects:

```rust
use filament::expression::{case, state, switch, when};
use filament::forms::{InputType, TextInput};

TextInput::new("contact")
    .label(when(
        state("contact_by").is("phone"),
        "Phone number",
        "Email address",
    ))
    .input_type(switch(
        state("contact_by"),
        InputType::Email,
        [case("phone", InputType::Tel)],
    ))
```

## Following expressions in the browser

The note beside each method says whether the browser follows its expressions, only the server evaluates them, or it doesn't accept them. A custom component sends an expression to the browser with `Props::prop()`, as the [custom components documentation](custom-components#following-expressions) explains.

A [form](../forms/overview) inside a section that an expression disables doesn't follow that expression in the browser. Disable it with a closure, or put the expression on the inner form's fields.

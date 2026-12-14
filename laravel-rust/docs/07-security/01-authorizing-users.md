---
title: Authorizing users
---

## Introduction

A panel's [middleware](../panels/overview#protecting-a-panel) protects its pages and component requests. It does not decide what each user may see or change inside the panel. Check those permissions from the request in your callbacks.

Filament checks submitted browser values against each field's settings and the [rules](../forms/overview#adding-validation-rules) you add. Validation does not authorize access. Treat all browser input as untrusted:

- The form's state, which setting closures can read before validation, and the values your submit handler receives.
- A method's arguments, and a select's search.
- A hook's old value, `context.old()`.

A user can send any values, call any method of a component on the page, and make any branch of a [`schema()`](../schemas/overview#working-out-components-from-the-forms-state) callback appear.

## Reading the user from the request

Read the logged-in user from `context.request()` to authorize or scope what a closure returns, such as the records a select may search. Never decide what a user may see or change from the form's state alone.

## Protecting values

Hiding or disabling a field protects its value only when the decision comes from the request:

- Hide what a user mustn't see with a fixed value or a closure, which leaves it out of the page. A component that an [expression](../schemas/expressions) hides is still sent to the browser, with everything inside it.
- Disable what a user mustn't change with a closure that reads the user's permissions. The form's state comes from the browser, so an expression, or a closure that reads the form's state, can be turned off by the user.
- Never put secrets, or values only some users may see, in an expression, since every value written into one reaches the browser.

## Checking the submission

The submit handler receives values the user chose. Check that the user may change each record and value before you save it, as you would in any controller. Return an `InvalidInput` for values the user may not choose, so their messages show under the fields.

## Validating with the database

Database rules in a field's [`rules()`](../forms/overview#adding-validation-rules), such as `Rule::unique()` and `Rule::exists()`, query with values from the browser. They need Laravel Rust's `database` feature. Validation doesn't authorize anything, so:

- Scope each rule to the rows the user may access with `.filter()`, such as `col("team_id").eq(team_id)`, with the team read from the request or the bound record, never from the form's state.
- Take the ID a `unique` rule ignores from the server, such as the [bound record](../forms/subjects) in a `rules()` closure. Never read it from the form's state, where the user could set any ID.
- Rules that read the request, such as `ignore_user()`, `ignore_route()`, route filters and `Rule::current_password()`, don't work in `rules()`, which validates without a request. They fail the request with a `500`. Use `.ignore(id)` with an ID read on the server instead.

```rust
use filament::Context;
use filament::forms::TextInput;
use laravel::validation::{DatabaseRules, Rule};

use crate::models::Post;

TextInput::new("slug")
    .rules(|context: Context| async move {
        let id = context.subject::<Post>()?.map(|post| post.id);

        Ok(vec![Rule::unique(Post::slug)
            .ignore(id)
            .into()])
    })
```

## Checking methods

A method's arguments and the form's state come from the browser. Authorize the user before querying with them in [custom component methods](../schemas/custom-components#adding-methods) and a select's [search and selection resolver](../forms/select#searching-the-server). The resolver must apply the same authorization scope as the search; labels alone do not grant access.

---
title: Authorizing users
---

## Introduction

A panel's [middleware](../panels/overview#protecting-a-panel) decides who may open the panel and send its requests. It doesn't decide what each user may see or change inside it. Your callbacks decide that, from the request.

## Treating browser input as untrusted

Validation checks values against your fields' settings and [rules](../forms/validation), not the user's permissions. A user can send any values, call any method of a visible component, and make any branch of a [`schema()` callback](../schemas/overview#working-out-components-from-the-forms-state) appear. Treat these as untrusted:

- The form's state, which every callback reads, and the values your submit handler receives.
- A method's arguments, and a select's search.
- A hook's old value, `context.old()`.

## Reading the user from the request

Read the signed-in user from `context.request()`, and use it to authorize or scope what a callback returns, such as the records a select may search:

```rust
use filament::Context;
use filament::schemas::Section;

use crate::models::{Post, PostPolicy};

Section::new("Administration")
    .visible(|context: Context| async move {
        let Some(post) = context.subject::<Post>()? else {
            return Ok(false);
        };

        context.request().can(PostPolicy::update, &*post).await
    })
```

Never decide what a user may see or change from the form's state alone.

## Hiding and disabling values

Hiding or disabling a field protects its value only when the decision comes from the request:

- Hide what a user mustn't see with a fixed value or a callback, which leaves it out of the page. A component that an [expression](../schemas/expressions) hides is still sent to the browser, with everything inside it.
- Disable what a user mustn't change with a callback that reads the user's permissions. An expression, or a callback that reads the form's state, follows values the user controls.
- Never put secrets, or values only some users may see, in an expression. Every value in one reaches the browser.

## Checking the submission

Your submit handler receives validated values, not permission to save them. Check that the user may change each record and value before saving. Return an `InvalidInput` to show a message under a field, or use Laravel Rust's authorization, such as `user.authorize()`, to deny the operation.

## Validating with the database

Database rules such as `Rule::unique()` and `Rule::exists()` check a table, not whether the user may read its records. Scope them to the user's records, and take any ID they ignore from the server, such as the [bound record](../forms/subjects), never from the form's state:

```rust
use filament::Context;
use filament::forms::TextInput;
use laravel::OrAbort;
use laravel::validation::{DatabaseRules, Rule};

use crate::models::{Post, User};

TextInput::new("slug")
    .rules(|context: Context| async move {
        let user = context.request().user::<User>().await?.or_abort(401)?;
        let id = context.subject::<Post>()?.map(|post| post.id);

        Ok(vec![Rule::unique(Post::slug)
            .filter(Post::user_id.eq(user.id))
            .ignore(id)
            .into()])
    })
```

Laravel Rust validates `rules()` without a request, so rules that read one, such as `ignore_user()` and `Rule::current_password()`, fail the request with a `500`. Read the user in the closure instead, as above.

Two requests can pass a uniqueness check at the same time, so back the column with a unique index too.

## Checking methods

Authorize the user before querying with a method's arguments or the form's state, in [custom component methods](../schemas/custom-components) and a select's [search results and option labels](../forms/select#returning-custom-search-results). `get_option_labels_using()` must apply the same scope as the search, since it validates the options the user chose.

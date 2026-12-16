---
title: Authorizing users
---

## Introduction

A panel's [access policy](../panels/authentication) or [middleware](../panels/overview#protecting-a-panel) decides who may open the panel and send its requests. Your callbacks decide what each user may see or change inside it.

## Treating browser input as untrusted

Validation checks values against your fields' settings and [rules](../forms/validation), not the user's permissions. A user can send any values, call any method of a visible component, and make any branch of a [`schema()` callback](../schemas/overview#working-out-components-from-the-forms-state) appear. Treat these as untrusted:

- The form's state, which every callback reads, and the values your submit handler receives.
- A method's arguments, and a select's search.
- A hook's old value, `context.old()`.

## Reading the user from the request

Use the request to check the signed-in user's permissions. Both panel login and your application's middleware use [Laravel Rust's authentication guard](../panels/authentication):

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

If you're editing another user, use `context.request().user::<User>().await?` for the signed-in user and `context.subject::<User>()?` for the [record being edited](../forms/subjects). The user lookup returns `None` for guests and fails if you haven't configured a guard for `User`.

Root model persistence requires [`authorize_using()`](../forms/persistence#resolving-and-authorizing-records). Actions run without a permission check unless you [authorize them separately](../actions/overview#authorizing-and-controlling-execution).

Never decide what a user may see or change from the form's state alone.

## Hiding and disabling values

Hiding or disabling a field protects its value only when the decision comes from the request:

- Hide what a user mustn't see with a fixed value or a callback, which leaves it out of the page. A component that an [expression](../schemas/expressions) hides is still sent to the browser, with everything inside it.
- Disable what a user mustn't change with a callback that reads the user's permissions. An expression, or a callback that reads the form's state, follows values the user controls.
- Never put secrets, or values only some users may see, in an expression. Every value in one reaches the browser.

## Checking the submission

Your submit handler receives validated values, not permission to save them. Check that the user may change each record and value before saving. Return an `InvalidInput` to show a message under a field, or use Laravel Rust's authorization, such as `user.authorize()`, to deny the operation.

## Validating with the database

Database rules such as `unique()` and `exists()` check a table, not whether the user may read its records. Scope them to the user's records with `unique_modify_rule_using()` and `exists_modify_rule_using()`. `unique()` ignores the form's [subject](../forms/subjects); take any other record it ignores from the server, never from the form's state:

```rust
use filament::forms::TextInput;
use laravel::OrAbort;

use crate::models::{Post, User};

TextInput::new("slug")
    .unique(Post::slug)
    .unique_modify_rule_using(|context, rule| async move {
        let user = context.request().user::<User>().await?.or_abort(401)?;

        Ok(rule.filter(Post::user_id.eq(user.id)))
    })
```

Laravel Rust validates rules without a request, so rules that read one, such as `ignore_user()` and `Rule::current_password()`, fail the request with a `500`. Read the user in a closure instead, as above.

Two requests can pass a uniqueness check at the same time, so back the column with a unique index too.

## Checking methods

Authorize the user before querying with a method's arguments or the form's state, in [custom component methods](../schemas/custom-components) and a select's [search results and option labels](../forms/select#returning-custom-search-results). `get_option_labels_using()` must apply the same scope as the search, since it validates the options the user chose.

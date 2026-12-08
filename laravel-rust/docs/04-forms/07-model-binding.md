---
title: Model binding
---

## Introduction

A binding supplies trusted model context to a form and its callbacks. It does not fill fields, save records, grant permissions or manage transactions. Forms without a binding continue to work with data and services alone. Binding carries your model type unchanged; it does not require an ORM adapter or enable a database driver.

For opt-in native root and owned relationship writes, use [persistence](persistence) instead. The manual binding workflow on this page remains available.

## Identifying a model without a record

Use `Binding::model()` when creating a record. It identifies your model type without constructing an empty record or interpreting its primary key:

```rust
use filament_laravel::Binding;
use filament_laravel::forms::Form;

pub struct Post {
    pub id: u64,
    pub title: String,
}

Form::new("post")
    .binding(Binding::model::<Post>())
```

In callbacks, `context.model()` returns the host type's `TypeId`, and `context.record::<Post>()?` returns `Option<Arc<Post>>`. Model-only binding returns `None`, even for a model whose key has a default value. Asking for a different model type is a developer error. The record retains its native key and database connection on the server; neither the model nor the record is serialized as form state.

## Resolving and authorizing an existing record

Add `record_using()` to resolve an existing record. Perform a scoped lookup and explicitly authorize the intended action before returning it. For example, using your application's models:

```rust
use crate::models::{Post, PostPolicy, User};
use filament_laravel::{Binding, Context};
use filament_laravel::forms::Form;
use laravel::OrAbort;
use laravel::auth::Authorizable;

pub fn edit_form(selected: u64) -> Form {
    Form::new("post")
        .binding(Binding::model::<Post>().record_using(move |context: Context| async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            let post = Post::query()
                .filter(Post::user_id.eq(user.id))
                .find_or_fail(selected)
                .await?;
            user.authorize(PostPolicy::update, &post).await?;
            Ok(post)
        }))
}
```

The resolver runs on each request that uses the scope, including render, search, live updates and submission, before dependent schema callbacks, defaults, conversion, validation or handlers. Filament caches a resolved scope only within that request. It may resolve again when the input state, containing state path or parent record changes, so keep resolution read-only. Lookup and authorization errors retain their host status, including an intentional `404` denial; failure never becomes a creation form. The resolver's return type must match the configured model.

> [!WARNING]
> Route parameters, form state, hidden IDs and repeater keys are untrusted selectors, not permission to bind a record. Scope the lookup and check authorization on every request. Successful lookup alone is not authorization. Binding does not authorize your application's writes or related records.

## Mapping attributes to fields

Use the existing `fill_using()` callback to project only attributes the form needs, renaming or nesting them as necessary:

```rust
use filament_laravel::{Binding, Context};
use filament_laravel::forms::{Form, TextInput};
use serde_json::json;

pub struct Post {
    pub id: u64,
    pub title: String,
    pub body: Option<String>,
}

Form::new("post")
    .binding(Binding::model::<Post>())
    .fill_using(|context: Context| async move {
        Ok(context.record::<Post>()?.map(|post| json!({
            "headline": post.title,
            "body": post.body,
        })))
    })
    .schema([
        TextInput::new("headline").required(true),
        TextInput::new("body"),
    ])
```

With model-only binding this fill returns `None`, leaving fields to their defaults. With an existing-record resolver it projects the bound record. Missing keys use field defaults; explicit `null` replaces them. Field conversion, hidden/disabled protection and submission settings are unchanged. Submission still receives separate input for your application to map explicitly to model writes or services. There is no automatic mass assignment or persistence.

## Inheriting and overriding context

Ordinary containers and repeater items inherit their nearest binding. A state path only nests values; it never selects a related record. The same `binding()` setting is available on layout components, custom components and fields.

An explicit child binding replaces both model and record. `Binding::model::<Post>()` clears the inherited record even when the type matches; `Binding::data_only()` clears both. A child resolver receives the parent's context for scoped lookup and authorization, while the child's callbacks and descendants receive its resolved context. Siblings remain independent, and every `Form` starts a fresh binding boundary.

Give dynamic scopes distinct component keys when they represent distinct records or roles, including when a selector changes the logical parent. Filament does not infer record identity from ORM keys. Repeater keys address items, never authorize records. With passive binding, relationship loading and persistence require separate application code; opt-in [persistence mappings](persistence#saving-owned-relationships) are a separate form configuration.

Reuse a binding configuration when rebuilding the same existing-record scope inside `schema_using()`. Replacing its resolver configuration resolves a new record; cloning a `Binding` keeps its configuration and any request-local replacement.

## Rebinding after an application write

After your submit handler or a writing component method explicitly creates or updates a record, call `context.rebind(post)?` with that returned model. The replacement must match the bound model. During the handler, `record()` sees the staged replacement. Filament publishes it only when the handler succeeds, invalidates derived fills and schemas, and refreshes child resolvers whose parent changed. A model-only child override remains independent.

A state-only ancestor refresh preserves a successful child replacement. A different ancestor key or binding configuration, or explicit parent rebinding, resets dependent existing-record scopes.

Rebinding itself does not clear form input. A successful submit still refills normally, now using the replacement. A failed submit handler does not publish its replacement or refill away the user's input. Reading methods and display callbacks cannot rebind. Application writes, error handling and rollback remain your responsibilities; returning an error does not undo a database write.

The replacement lasts only for this request. Your next request must resolve and authorize the record again using an edit route or a server-owned continuation, not a browser-editable bound ID. The authenticated Post editor in `src/filament/app/posts.rs` uses a server-session continuation keyed by user; `tests/posts.rs` exercises creation, editing, forged IDs and revoked ownership. Its Settings form remains a data-only example.

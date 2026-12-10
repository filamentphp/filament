---
title: Subjects
---

## Introduction

A subject supplies a server-owned type and optional object to a component and its callbacks. It does not fill fields, save records, grant permissions or manage transactions. You can bind a model, DTO, service or another native struct. Forms without a subject continue to work with data and services alone. An ordinary application struct and string-named fields do not require Filament's `database` feature. The native model descriptors shown below require that feature and a Laravel database driver.

For opt-in native root and owned relationship writes, use [persistence](persistence) instead. The manual subject workflow on this page remains available.

## Identifying a type without an object

Use `Subject::of()` to identify a type without constructing an object, such as for a creation form:

```rust
use crate::models::Post;
use filament::Subject;
use filament::forms::Form;

Form::new("post")
    .subject(Subject::of::<Post>())
```

In callbacks, `context.subject_type()` returns the native type's `TypeId`, and `context.subject::<Post>()?` returns `Option<Arc<Post>>`. A type-only subject returns `None`, regardless of default primary-key values. Asking for a different subject type is a developer error. Neither the type nor the object is serialized as form state.

## Resolving and authorizing an existing record

Add `resolve_using()` to resolve an existing object. For records, perform a scoped lookup and explicitly authorize the intended action before returning it. For example, using your application's models:

<DynamicSetting language="rust" methods="resolve_using()" expressions="none" />

```rust
use crate::models::{Post, PostPolicy, User};
use filament::{Subject, Context};
use filament::forms::Form;
use laravel::OrAbort;
use laravel::auth::Authorizable;

pub fn edit_form(selected: u64) -> Form {
    Form::new("post")
        .subject(Subject::of::<Post>().resolve_using(move |context: Context| async move {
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
> Route parameters, form state, hidden IDs and repeater keys are untrusted selectors, not permission to bind a record. Scope the lookup and check authorization on every request. Successful lookup alone is not authorization. Binding a subject does not authorize your application's writes or related records.

## Mapping attributes to fields

Use the existing `fill_using()` callback to project only attributes the form needs, renaming or nesting them as necessary. For example, using your application's native Laravel `#[model]` type `Post`:

```rust
use crate::models::Post;
use filament::{Subject, Context};
use filament::forms::{Form, TextInput};
use serde_json::json;

Form::new("post")
    .subject(Subject::of::<Post>())
    .fill_using(|context: Context| async move {
        Ok(context.subject::<Post>()?.map(|post| json!({
            "title": post.title,
            "body": post.body,
        })))
    })
    .schema([
        TextInput::new(Post::title)
            .required(true),
        TextInput::new(Post::body),
    ])
```

With a type-only subject this fill returns `None`, leaving fields to their defaults. With an existing-record resolver it projects the bound record. Missing keys use field defaults; explicit `null` replaces them. Field conversion, hidden/disabled protection and submission settings are unchanged. A native descriptor names a field but does not activate filling or writing on a passive subject. Submission still receives separate input for your application to map explicitly to model writes or services. There is no automatic mass assignment or persistence.

For an intentional rename, use `TextInput::new("headline").attribute(Post::title)` and project `headline` from `fill_using()`; see [mapping allowed attributes](persistence#mapping-allowed-attributes). With passive subject, your submit handler still maps that input explicitly.

## Inheriting and overriding context

Ordinary containers and repeater items inherit their nearest subject. A state path only nests values; it never selects a related record. The same `subject()` setting is available on layout components, custom components and fields.

An explicit child subject replaces both type and object. `Subject::of::<Post>()` clears the inherited object even when the type matches; `Subject::none()` clears both. A child resolver receives the parent's context for scoped lookup and authorization, while the child's callbacks and descendants receive its resolved context. `context.parent_subject::<Post>()?` reads the immediate parent's object. Siblings remain independent, and every `Form` starts a fresh subject boundary.

Give dynamic scopes distinct component keys when they represent distinct records or roles, including when a selector changes the logical parent. Filament does not infer record identity from ORM keys. Repeater keys address items, never authorize records.

You may use `relationship(Post::comments)` beneath an application-resolved passive subject to scope descendant callbacks through the owner's native relationship. Owned-cardinality and native model-connection checks still apply, and existing collection selectors resolve only within that owner. Optional child `ModelPersistence` authorization adds read checks before exposing a related record to callbacks.

This does not opt the form into persistence: relationships do not fill form state, write records or automatically authorize the root. Your subject resolver remains responsible for root access, `fill_using()` for loading state, and manual handlers for authorizing and performing writes. The automatic root `Read`, `Create` and `Update` checks and transaction boundary described in [persistence](persistence#saving-owned-relationships) apply only when the form explicitly configures `persistence()`.

Reuse a subject configuration when rebuilding the same existing-record scope inside `schema()`. Replacing its resolver configuration resolves a new record; cloning a `Subject` keeps its configuration and any request-local replacement.

## Replacing the subject after an application write

After your submit handler or a writing component method explicitly creates or updates an object, call `context.replace_subject(post)?` with that object. The replacement must match the subject type. During the handler, `subject()` sees the staged replacement. Filament publishes it only when the handler succeeds, invalidates derived fills and schemas, and refreshes child resolvers whose parent changed. A type-only child override remains independent.

A state-only ancestor refresh preserves a successful child replacement. A different ancestor key or subject configuration, or explicit parent subject replacement, resets dependent existing-record scopes.

Replacing the subject itself does not clear form input. A successful submit still refills normally, now using the replacement. A failed submit handler does not publish its replacement or refill away the user's input. Reading methods and display callbacks cannot replace records. Application writes, error handling and rollback remain your responsibilities; returning an error does not undo a database write.

The replacement lasts only for this request. Your next request must resolve and authorize the record again using an edit route or a server-owned continuation, not a browser-editable bound ID. The authenticated Post editor in `src/filament/app/posts.rs` uses a server-session continuation keyed by user; `tests/posts.rs` exercises creation, editing, forged IDs and revoked ownership. Its Settings form remains a data-only example.

---
title: Subjects
---

## Introduction

A subject supplies a server-owned type and optional object to callbacks. It does not fill fields, save records, grant permissions or manage transactions. You may bind a model, service, another struct or a JSON value. [Entries](../infolists/overview#reading-structured-data) read JSON subjects by name. Forms without a subject work with data and services alone.

Ordinary structs and string-named fields do not need Filament's `database` feature. The native model descriptors below need that feature and a Laravel database driver. To load and save models automatically, use [persistence](persistence) instead.

## Identifying a type without an object

Use `Subject::of()` to identify a type without constructing an object, such as for a creation form:

```rust
use filament::Subject;
use filament::forms::Form;

use crate::models::Post;

Form::new("post")
    .subject(Subject::of::<Post>())
```

In callbacks, `context.subject_type()` returns the native type's `TypeId`, and `context.subject::<Post>()?` returns `Option<Arc<Post>>`. A type-only subject returns `None`, regardless of default primary-key values. Asking for a different subject type is a developer error. Neither the type nor the object is serialized as form state.

## Resolving and authorizing an existing record

Add `resolve_using()` to resolve an existing object. For records, perform a scoped lookup and explicitly authorize the intended action before returning it. For example, using your application's models:

<DynamicSetting language="rust" methods="resolve_using()" expressions="none" />

```rust
use filament::forms::Form;
use filament::{Context, Subject};
use laravel::OrAbort;
use laravel::auth::Authorizable;

use crate::models::{Post, PostPolicy, User};

pub fn edit_form(selected: u64) -> Form {
    Form::new("post")
        .subject(Subject::of::<Post>()
            .resolve_using(move |context: Context| async move {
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

The resolver runs before callbacks that use the subject, on each render, search, live update and submission that needs it. It may run more than once in a request when the state or parent changes, so keep it read-only. It must return the configured type. Lookup and authorization errors keep their status; a failed lookup never becomes a creation form.

> [!WARNING]
> Route parameters, form state, hidden IDs and repeater keys are untrusted selectors, not permission to bind a record. Scope the lookup and check authorization on every request. Successful lookup alone is not authorization. Binding a subject does not authorize your application's writes or related records.

## Mapping attributes to fields

Use the existing `fill_using()` callback to project only attributes the form needs, renaming or nesting them as necessary. For example, using your application's native Laravel `#[model]` type `Post`:

```rust
use filament::forms::{Form, TextInput};
use filament::{Context, Subject};
use serde_json::json;

use crate::models::Post;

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

With a type-only subject this fill returns `None`, leaving fields to their defaults. With a resolver it loads the bound record's values. Missing keys use defaults; explicit `null` replaces them. Native descriptors name fields but do not load or save their values by themselves. Your submit handler still maps the input to model writes or services.

For an intentional rename, use `TextInput::new("headline").attribute(Post::title)` and return `headline` from `fill_using()`; see [mapping allowed attributes](persistence#mapping-allowed-attributes). With a passive subject, your submit handler still maps that input explicitly.

## Inheriting and overriding context

Ordinary containers and repeater items inherit their nearest subject. You can set `subject()` on a schema for all its children, or on a layout component, custom component or field for that component and its children. A body schema doesn't change the subject of its owner or its named slots. State paths nest field values and JSON entry lookups but never select related records.

An explicit child subject replaces both type and object. `Subject::of::<Post>()` clears the inherited object even when the type matches; `Subject::none()` clears both. A child resolver receives the parent's context for scoped lookup and authorization, while the child's callbacks and descendants receive its resolved context. `context.parent_subject::<Post>()?` reads the immediate parent's object. Siblings remain independent, and every `Form` starts a fresh subject boundary.

Give dynamic scopes distinct component keys when they represent distinct records or roles, including when a selector changes the logical parent. Filament does not infer record identity from ORM keys. Repeater keys address items, never authorize records.

You may use `relationship(Post::comments)` beneath an application-resolved passive subject to scope descendant callbacks through the owner's native relationship. Owned-cardinality and native model-connection checks still apply, and existing collection selectors resolve only within that owner. Optional child `ModelPersistence` authorization adds read checks before exposing a related record to callbacks.

This does not opt the form into persistence: relationships do not fill form state, write records or automatically authorize the root. Your subject resolver remains responsible for root access, `fill_using()` for loading state, and manual handlers for authorizing and performing writes. The automatic root `Read`, `Create` and `Update` checks and transaction boundary described in [persistence](persistence#saving-owned-relationships) apply only when the form explicitly configures `persistence()`.

Reuse a subject configuration when rebuilding the same existing-record scope inside `schema()`. Replacing its resolver configuration resolves a new record; cloning a `Subject` keeps its configuration and any request-local replacement.

## Replacing the subject after an application write

After your submit handler or a writing component method creates or updates an object, call `context.replace_subject(post)?` with it. The replacement must match the subject type. The handler sees it immediately, but other callbacks receive it only after the handler succeeds. Child resolvers run again when their parent changes. A type-only child keeps its own replacement when you replace the object in the same parent scope, but not when you move the child to a different parent scope or state container.

A state-only ancestor refresh preserves a successful child replacement. A different ancestor key or subject configuration, or explicit parent subject replacement, resets dependent existing-record scopes.

Replacing the subject itself does not clear form input. A successful submit still refills normally, now using the replacement. A failed submit handler does not publish its replacement or refill away the user's input. Reading methods and display callbacks cannot replace records. Application writes, error handling and rollback remain your responsibilities; returning an error does not undo a database write.

The replacement lasts only for this request. On the next request, resolve and authorize the record again using an edit route or a server-owned continuation, such as a record ID stored in the signed-in user's session. Do not trust a browser-editable bound ID.

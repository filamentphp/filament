---
title: Persistence
---

## Introduction

Use `Form::persistence()` to load and save a native Laravel model and its mapped, owned relationships. Without `record_using()`, the form creates its own root record; with it, the form updates the resolved record. Each form owns an independent root, even when sibling forms use the same model type. Submitting one never saves the others.

Enable Filament's `database` feature and a Laravel database driver, such as `database-sqlite`. Data-only forms and passive [model binding](model-binding) need neither. Persistence replaces the form's `binding()`, `fill_using()` and `submit_using()` settings; combining them is a configuration error. Those APIs remain available for manual writes and service-backed forms.

For example, using your application's native `Post` model and authorization helper:

```rust
use crate::models::{Post, authorize_post};
use filament_laravel::forms::{Form, TextInput};
use filament_laravel::persistence::Persistence;

Form::new("post")
    .persistence(Persistence::<Post>::new()
        .authorize_using(authorize_post)
        .attribute("headline", Post::title)
        .attribute("body", Post::body))
    .schema([
        TextInput::new("headline").required(true),
        TextInput::new("body"),
    ])
```

`authorize_post` is application code with the signature `async fn(Context, Operation) -> laravel::Result<()>`, not a Filament helper. It must check your authenticated user's permissions for each operation described below.

## Resolving and authorizing records

Use `record_using()` for an existing root. Scope the native lookup to records the current user may access:

```rust
use crate::models::{Post, User, authorize_post};
use filament_laravel::Context;
use filament_laravel::persistence::Persistence;
use laravel::OrAbort;

pub fn edit_post(selected: u64) -> Persistence<Post> {
    Persistence::<Post>::new()
        .record_using(move |context: Context| async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            Post::query()
                .filter(Post::user_id.eq(user.id))
                .find_or_fail(selected)
                .await
        })
        .authorize_using(authorize_post)
        .attribute("headline", Post::title)
}
```

A failed lookup retains its error status; it never falls back to creation. Resolution and authorization run on each request that uses the form, not only on submit. Browser IDs and route parameters are selectors, not authorization.

Every mapping requires `authorize_using()`. Filament fails closed without it and calls it with `Operation::Read`, `Create`, `Update` or `Delete` as needed. Delegate these checks to your native Laravel policies or gates. `Read` protects loading records into state or callback context; it does not grant write permission. The callback may run more than once, so keep it read-only.

In authorization and save callbacks, `context.record::<Post>()?` supplies the native existing record, or `None` during creation. A related mapping's `context.parent_record::<Post>()?` supplies its immediate owner, including a newly saved parent. The root has no parent context. Asking for the wrong model type is a developer error. State remains untrusted input, separate from these records.

## Mapping allowed attributes

`attribute("headline", Post::title)` maps a state path to a typed native column in both directions. Only configured attributes are loaded and written by the native writer; Filament does not mass-assign the form state. Missing submitted paths leave columns unchanged on update. Writable primary-key mappings are rejected. Normal defaults, conversion, validation, hidden/disabled protection and submitted-state transformations still apply before persistence.

Use `value()` for a server-controlled column without adding it to form state:

```rust
use crate::models::{Post, User, authorize_post};
use filament_laravel::Context;
use filament_laravel::persistence::Persistence;
use laravel::OrAbort;

Persistence::<Post>::new()
    .authorize_using(authorize_post)
    .attribute("headline", Post::title)
    .value(Post::user_id, |context: Context| async move {
        Ok(context.request().user::<User>().await?.or_abort(401)?.id)
    })
```

`value()` also accepts a fixed value or an [expression](../schemas/expressions), evaluated only on the server. An expression that reads form state does not make that input trusted. Server values run after mapped input, so they override browser input for the same column. Choose values appropriate for both creation and updates; the callback runs for each native write.

## Saving owned relationships

Add `has_one()` or `has_many()` with a form state path, a native relationship and another mapping. For example, if your `Post` declares owned `metadata` and `comments` relationships:

```rust
use crate::models::{Comment, Post, PostMetadata, authorize_comment, authorize_metadata, authorize_post};
use filament_laravel::persistence::Persistence;

Persistence::<Post>::new()
    .authorize_using(authorize_post)
    .attribute("headline", Post::title)
    .has_one("metadata", Post::metadata, Persistence::<PostMetadata>::new()
        .authorize_using(authorize_metadata)
        .attribute("summary", PostMetadata::summary))
    .has_many("comments", Post::comments, Persistence::<Comment>::new()
        .authorize_using(authorize_comment)
        .attribute("body", Comment::body))
```

The related authorization helpers are application code with the same signature as `authorize_post`. Each must check its own model operations and ownership using `record()` and `parent_record()`. Related records are resolved through the native relationship, not a global model lookup. Related mappings cannot configure `record_using()` or `after_save()`.

The submitted shape determines the write:

- An absent relationship path leaves it unchanged.
- A singular object creates or updates the owned record. Explicit `null` deletes it after `Delete` authorization.
- A collection is a list of objects. An item without `_record` (or with `null`) creates a record. An existing `_record` must select a native ID within this parent's relationship; duplicate or out-of-scope selectors fail. Existing rows omitted from the submitted list are individually authorized for deletion. An empty list deletes all existing rows after authorization.

> [!WARNING]
> `_record` is untrusted record identity, separate from a repeater's browser item key. Enable [`record_identity(true)`](repeater#editing-related-records) on each repeater that edits a mapped collection. Without it, selectors are lost: items become creates and omitted existing records become deletes. A state path or passive binding alone does not connect a component to a related record. Select and Section persistence integrations are not provided yet.

The root and mapped related writes run in one native transaction on one database connection. A failure in a mapped write or authorization check rolls back that transaction. Use one connection for the whole tree. Resolved records must use their model's configured connection, or the application's default when none is configured; per-query connection overrides to another database are rejected. Belongs-to and many-to-many mappings are not supported.

When deleting an owned record, Filament recursively authorizes and deletes its mapped owned descendants before deleting their owner, in the same transaction. Database cascades and model hooks affecting records outside the mapped tree remain your application's responsibility, including authorization and any further cleanup.

## Continuing after a save

Filament rebinds the saved root and refills the form after a successful submission. `after_save()` runs after the transaction commits, with that root in `context.record::<Post>()?`. Use it to store a server-session continuation or arrange an edit-route continuation, so a later request resolves the newly created record rather than creating again. Rebinding is request-local; it does not select a record for the next request.

Inside an enclosing transaction, `after_save()` waits for the outermost commit; rolling back discards it. An error in the hook cannot roll back committed data and follows native Laravel after-commit error handling. Do not use it for database work that must be atomic with the mapped writes.

## Replacing the native write

Use `Persistence::save()` for a custom write of one mapped model. Its callback receives `Context` and a deserialized input type, and must return the saved native model. Authorization, the surrounding transaction and mapped related writes still run. For a related create, preserve the owning native relationship; Filament checks that the returned record belongs to it.

The custom callback receives submitted state, not an attribute-filtered write set. It replaces native attribute and server-`value()` assignment, so explicitly allow-list input and apply server-controlled values yourself. Keep database work on the transaction's native connection; external side effects are not rolled back.

## Deleting a root record

Persistence does not delete the root. Implement root deletion as an explicit application action with its own scoped lookup, authorization, transaction and related-record policy. Removing a form, clearing its state or omitting it from a schema never requests root deletion.

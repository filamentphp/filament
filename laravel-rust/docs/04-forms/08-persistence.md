---
title: Model persistence
---

## Introduction

Use `Form::persistence()` to load and save a native Laravel model and its configured owned relationships. Fields declare the attributes, and schema components declare the relationships; you do not repeat them in a separate mapping tree. Without `record_using()`, the form creates its own root record; with it, the form updates the resolved record. Each form owns an independent root, even when sibling forms use the same model type. Submitting one never saves the others.

Enable Filament's `database` feature and a Laravel database driver, such as `database-sqlite`. Data-only forms and passive [subjects](subjects) need neither. `ModelPersistence` replaces the form's `subject()`, `fill_using()` and `submit_using()` settings; combining them is a configuration error. Those APIs remain available for manual writes and service-backed forms.

For example, using your application's native `Post` model and authorization helper:

```rust
use crate::models::{Post, authorize_post};
use filament::forms::{Form, TextInput};
use filament::persistence::ModelPersistence;

Form::new("post")
    .persistence(ModelPersistence::<Post>::new()
        .authorize_using(authorize_post))
    .schema([
        TextInput::new(Post::title)
            .required(true),
        TextInput::new(Post::body),
    ])
```

`authorize_post` is application code with the signature `async fn(Context, Operation) -> laravel::Result<()>`, not a Filament helper. It must check your authenticated user's permissions for each operation described below.

## Resolving and authorizing records

Use `record_using()` for an existing root. Scope the native lookup to records the current user may access:

<DynamicSetting language="rust" methods="record_using() authorize_using()" expressions="none" />

```rust
use crate::models::{Post, User, authorize_post};
use filament::Context;
use filament::persistence::ModelPersistence;
use laravel::OrAbort;

pub fn edit_post(selected: u64) -> ModelPersistence<Post> {
    ModelPersistence::<Post>::new()
        .record_using(move |context: Context| async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            Post::query()
                .filter(Post::user_id.eq(user.id))
                .find_or_fail(selected)
                .await
        })
        .authorize_using(authorize_post)
}
```

A failed lookup retains its error status; it never falls back to creation. Resolution and authorization run on each request that uses the form, not only on submit. Browser IDs and route parameters are selectors, not authorization.

Every form's root `ModelPersistence` requires `authorize_using()`. Filament fails closed without it and calls it with `Operation::Read`, `Create` or `Update` as needed. The root's create or update check protects every descendant write, including custom child saves and recursive deletion. `Read` protects loading records into state or callback context; it does not grant write permission. Filament does not discover policies automatically or replay the typed root authorizer against child models. Delegate root checks to your native Laravel policies or gates when appropriate. The callback may run more than once, so keep it read-only.

`filament::persistence::Operation` describes persistence work, not a form's UI mode or a Laravel policy ability. `Read` applies when loading an edit form too; explicitly map each operation to the native policy method your application requires, such as `PostPolicy::view` or `PostPolicy::update`. `Create`, `Update` and `Delete` describe changes to each record, so one submission can require all three for different related records.

Custom workflows such as publishing belong in an authorized `submit_using()` handler or registered component method, with their own native policy checks. A writing component method can change form state without saving records. Custom `save_using()` callbacks still require the normal persistence authorization; they do not add enum variants or replace the root permission check.

In authorization and save callbacks, `context.subject::<Post>()?` supplies the native existing record, or `None` during creation. A related mapping's `context.parent_subject::<Post>()?` supplies its immediate owner, including a newly saved parent. The root has no parent context. Asking for the wrong model type is a developer error. State remains untrusted input, separate from these records.

## Mapping allowed attributes

Pass a native column to a field constructor, such as `TextInput::new(Post::title)` or `Select::new(Post::category_id)`. It supplies the field's name and its typed native assignment in both directions. Custom fields can accept `impl Into<FieldName>` and pass it to `FieldBase::new()` to support the same constructors. String names remain available for data-only and manual forms; use `attribute(Post::title)` on a field only when its state name differs from its native attribute.

A string-only field in a persistent form is a helper, not a writable native attribute, even when its name matches a model column. It still participates in validation and submission, can select a dynamic schema, and reaches a custom `save_using()` callback unless excluded with `submitted(false)`. The native writer ignores it. Use the native descriptor constructor for attributes you intend to persist; Filament does not guess a native assignment from a string name.

Only declared fields are loaded and written by the native writer; Filament does not mass-assign arbitrary JSON. Layout `state_path()` settings nest the input source without changing the native attribute. `submitted(false)` still fills an attribute but excludes it from writes. Missing submitted paths leave columns unchanged on update. Primary-key writes and descriptors for a different model are rejected. Normal defaults, conversion, validation, hidden/disabled protection and submitted-state transformations still apply before persistence.

Model persistence uses the server schema that validation resolved, including per-item dynamic schemas. Helpers excluded with `submitted(false)` can select those schemas; projecting submitted values or transforming a field does not select a different write schema.

For an intentional name override:

```rust
use crate::models::Post;
use filament::forms::TextInput;

TextInput::new("headline")
    .attribute(Post::title)
    .required(true)
```

Use `value()` for a server-controlled column without adding it to form state:

```rust
use crate::models::{Post, User, authorize_post};
use filament::Context;
use filament::persistence::ModelPersistence;
use laravel::OrAbort;

ModelPersistence::<Post>::new()
    .authorize_using(authorize_post)
    .value(Post::user_id, |context: Context| async move {
        Ok(context.request().user::<User>().await?.or_abort(401)?.id)
    })
```

<DynamicSetting language="rust" methods="value()" expressions="server" />

An expression that reads form state does not make that input trusted. Server values run after mapped input, so they override browser input for the same column. Choose values appropriate for both creation and updates; the callback runs for each native write.

Calling `value()` again for the same column replaces its previous value or callback; replaced callbacks do not run. Values for other columns remain configured.

## Saving owned relationships

Configure `relationship()` on a state-path component for an owned singular record, or on an item field for an owned collection. The typed relationship infers the parent and child models. For example, if your `Post` declares owned `metadata` and `comments` relationships:

Keep the native relationship descriptor and the layout's state path explicit. Laravel PHP can infer relationship names from Repeater names and layout paths from relationship names; Laravel Rust retains native descriptors and explicit paths rather than deriving them from diagnostic metadata. Relationship components must have distinct state paths within each persistence scope, even when they have different component keys. Data-only components may still share state paths.

```rust
use crate::models::{Comment, Post, PostMetadata, authorize_post};
use filament::forms::{Form, Repeater, TextInput};
use filament::persistence::ModelPersistence;
use filament::schema::{Component, Section};

Form::new("post")
    .persistence(ModelPersistence::<Post>::new()
        .authorize_using(authorize_post))
    .schema([
        Component::from(TextInput::new(Post::title)),
        Section::new("Metadata")
            .state_path("metadata")
            .relationship(Post::metadata)
            .schema([TextInput::new(PostMetadata::summary)])
            .into(),
        Repeater::new("comments")
            .relationship(Post::comments)
            .schema([TextInput::new(Comment::body)])
            .into(),
    ])
```

Ordinary owned relationships need no child `ModelPersistence` or authorizer: the authorized root owns their write boundary. Related records are always resolved through the native relationship, not a global model lookup. Related mappings cannot configure `record_using()` or `after_save()`.

The root authorization and automatic writes described here apply only to forms configured with `persistence()`. Beneath an application-resolved [passive subject](subjects#inheriting-and-overriding-context), `relationship()` may instead supply scoped related callback context without filling or saving state. Your resolver and manual handlers remain responsible for root access and all writes; Filament does not implicitly authorize them.

For additional child checks, server values or a custom save, pass a typed `Relationship` configuration instead of the bare native relation:

```rust
use crate::models::{Comment, Post, authorize_comment};
use filament::forms::{Repeater, TextInput};
use filament::persistence::{ModelPersistence, Relationship};

Repeater::new("comments")
    .relationship(Relationship::new(Post::comments)
        .persistence(ModelPersistence::<Comment>::new()
            .authorize_using(authorize_comment)))
    .schema([TextInput::new(Comment::body)])
```

The optional child authorizer receives its own `Read`, `Create`, `Update` and `Delete` operations, with `subject()` and `parent_subject()` supplying its model and immediate owner. It adds checks and can never bypass a root denial. You may omit it when configuring only child server values or `save_using()`. This permission is local to the owned relationship: reusing that `ModelPersistence` as a form root still requires explicit root authorization.

To retain row order after saving and reloading, configure an integer order column on the related persistence policy:

```rust
use crate::models::{Comment, Post};
use filament::forms::{Repeater, TextInput};
use filament::persistence::{ModelPersistence, Relationship};

Repeater::new("comments")
    .relationship(Relationship::new(Post::comments)
        .persistence(ModelPersistence::<Comment>::new()
            .order_column(Comment::position)))
    .schema([TextInput::new(Comment::body)])
```

Add the integer `position` column to your related model and table. Filament writes positions starting at 1 in submitted order, after any collection submission transform, and loads by position with the primary key as a tie-breaker. You do not need a position field; submitted attributes and `value()` cannot override the assigned position.

A custom `save_using()` still receives the normal submitted data, then Filament writes its result's position inside the same transaction. Give the column a database default and mark the model field `#[default]` if your custom saver creates rows without setting it. Do not use an immediately checked unique constraint on positions: rows can temporarily share a position during a reorder.

Roots and singular relationships cannot configure an order column. Without an order column, collections load by primary key and reordering is not persisted.

The submitted shape determines the write:

- An absent relationship path leaves it unchanged.
- A singular object creates or updates the owned record. Explicit `null` deletes it after `Delete` authorization.
- A collection is a list of objects. An item without `_record` (or with `null`) creates a record. An existing `_record` must select a native ID within this parent's relationship; duplicate or out-of-scope selectors fail. Existing rows omitted from the submitted list are individually authorized for deletion. An empty list deletes all existing rows after authorization.

> [!WARNING]
> `_record` is untrusted record identity, separate from a repeater's browser item key. `relationship()` enables identity automatically for collection items, including custom item fields using the public field builders. A state path or passive subject alone does not connect a component to a related record. Select relationship persistence is not provided.

Descendant callbacks receive the related model's context automatically. Existing item selectors resolve only through the authorized owning relationship, with any configured child `Read` check applied before callbacks can use the record. New items receive the child model with no record, and `parent_subject()` supplies the owner when it exists. You do not need to reproduce the relationship as a subject tree.

Do not nest a relationship component inside a plain collection without its own `relationship()`. Such a collection has no related owner for its items, so Filament rejects the configuration instead of subject nested relationships to the root model.

The root and mapped related writes run in one native transaction on one database connection. A failure in a mapped write or authorization check rolls back that transaction. Use one connection for the whole tree. Resolved records must use their model's configured connection, or the application's default when none is configured; per-query connection overrides to another database are rejected. Belongs-to and many-to-many mappings are not supported.

When deleting an owned record, Filament recursively authorizes and deletes its mapped owned descendants before deleting their owner, in the same transaction. Database cascades and model hooks affecting records outside the mapped tree remain your application's responsibility, including authorization and any further cleanup.

For an omitted item, Filament reconstructs its schema from the stored native field values and field defaults, including `submitted(false)` helpers. The reconstructed item retains the full root source state and its own container, so ancestor reads still work. Base dynamic descendant relationships on those persisted values and reproducible defaults, not browser-only or hook-only helper state that no longer exists after an item is removed.

Reconstructed item closures still receive an item key and zero-based index. Rows added by a trusted collection transform use a synthetic key and their submitted position. An omitted row without a source item uses a synthetic key and its position in the related-record traversal. Neither identifies a persisted record: choose deletion schemas from stored values and defaults, never item keys or positions.

Hidden layouts and named slots do not skip this deletion discovery or their descendants' authorization checks. During normal loading, hidden dynamic schemas stay unevaluated; fixed children still load their protected server values.

Collection `submit_using()` callbacks may change or reorder items. Existing selectors retain their validated schema by native record ID. Items with a missing or `null` selector consume only the original new items' schemas, in their original order; they never borrow an existing record's schema. Additional items introduced by a trusted transform resolve their schema from their own values and field defaults in a new container with the full root source state.

Those additional items rebuild only their item schema. Hidden and disabled fields still require their respective submission opt-ins, but do not inherit those opt-ins from a containing Repeater outside the rebuilt schema. Configure the opt-ins on the affected fields when your transform creates such items.

Keep the correspondence of original new items when transforming a collection whose new items have different dynamic schemas. Without existing selectors, Filament cannot identify arbitrary reorderings of otherwise indistinguishable new items. Your transform is trusted application code and must preserve that correspondence or construct new items whose fields match the default-selected schema.

### Conditioning singular relationship writes

Singular relationship layouts save submitted data by default. Set `relationship_condition(false)` to skip creating a missing owned record, or to delete an existing one through its normal `Delete` authorization and recursive owned-descendant deletion. The condition is separate from `relationship()` and does not configure collections.

Each `relationship_condition()` call replaces the previous boolean, callback or expression without evaluating a replaced callback. Set it to `true` to restore unconditional create/update. Calling `relationship()` replaces the relationship and its optional child persistence configuration, but leaves the independently configured condition unchanged, regardless of call order.

<DynamicSetting language="rust" methods="relationship_condition()" expressions="server" />

For example, a helper excluded from writes can decide whether to keep metadata:

```rust
use crate::models::{Post, PostMetadata, authorize_post};
use filament::expression::state;
use filament::forms::{Form, TextInput};
use filament::persistence::ModelPersistence;
use filament::schema::{Component, Section};

Form::new("post")
    .persistence(ModelPersistence::<Post>::new()
        .authorize_using(authorize_post))
    .schema([
        Component::from(TextInput::new(Post::title)),
        TextInput::new("store_metadata")
            .default("yes")
            .submitted(false)
            .into(),
        Section::new("Metadata")
            .state_path("metadata")
            .relationship(Post::metadata)
            .relationship_condition(state("store_metadata").is("yes"))
            .schema([TextInput::new(PostMetadata::summary)])
            .into(),
    ])
```

> [!WARNING]
> A false condition deletes existing owned data; it does not merely hide or ignore it. Deletion remains scoped to the owning native relationship, and a denial anywhere in its recursive deletion rolls back the whole write transaction. Descendant conditions do not prevent that cleanup and are not evaluated during recursive deletion.

Conditions govern submitted singular paths only. An absent path, or one whose fields are excluded from submission, stays unchanged without evaluating its condition. Loading and ordinary reads never evaluate conditions or suppress related data. Visibility, disabled state and validation remain independent: a false condition does not exempt a submitted field from its validation rules.

Filament evaluates conditions after validation succeeds, using the full source state and related model scopes, before field submission transforms run or helpers are dropped. This happens before writing the owner: `parent_subject()` is `None` when the owner is new, including a new root. Write authorization still receives the newly saved parent. In collections, frozen decisions retain the original browser item containers and follow existing native record IDs through transforms. Additional rows introduced by a trusted collection transform evaluate their conditions from their own reconstructed values and defaults, with the full root source state, like their dynamic schemas. Excluded fields and relationship collections remain excluded in those fallback writes.

Expressions retain their normal readable-field boundary, even though this setting runs only on the server: a server-hidden driver field reads as `null` unless a non-server-hidden field shares its path. Use a callback reading `context.get()` or `context.get_string()` when the decision needs a server-only helper.

## Continuing after a save

Filament replaces the subject of the saved root and refills the form after a successful submission. `after_save()` runs after the transaction commits, with that root in `context.subject::<Post>()?`. Use it to store a server-session continuation or arrange an edit-route continuation, so a later request resolves the newly created record rather than creating again. Replacing the subject is request-local; it does not select a record for the next request.

<DynamicSetting language="rust" methods="after_save()" expressions="none" />

Inside an enclosing transaction, `after_save()` waits for the outermost commit; rolling back discards it. An error in the hook cannot roll back committed data and follows native Laravel after-commit error handling. Do not use it for database work that must be atomic with the mapped writes.

## Replacing the native write

Use `ModelPersistence::save_using()` for a custom write of one mapped model. Its callback receives `Context` and a deserialized input type, and must return the saved native model. Authorization, the surrounding transaction and mapped related writes still run. For a related create, preserve the owning native relationship; Filament checks that the returned record belongs to it.

<DynamicSetting language="rust" methods="save_using()" expressions="none" />

The custom callback receives submitted state, not an attribute-filtered write set. It replaces native attribute and server-`value()` assignment, so explicitly allow-list input and apply server-controlled values yourself. Keep database work on the transaction's native connection; external side effects are not rolled back.

## Deleting a root record

Model persistence does not delete the root. Implement root deletion as an explicit application action with its own scoped lookup, authorization, transaction and related-record policy. Removing a form, clearing its state or omitting it from a schema never requests root deletion.

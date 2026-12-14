---
title: Model persistence
---

## Introduction

Use `Form::persistence()` to load and save a native Laravel model and its owned relationships. Fields select the attributes to save; layout components and repeaters select the relationships. Each form creates its own root record unless you select an existing one with `record_using()`. Submitting one form never saves another, even when both use the same model type.

Enable Filament's `database` feature and a Laravel database driver, such as `database-sqlite`. Data-only forms and passive [subjects](subjects) need neither. `ModelPersistence` replaces the form's `subject()`, `fill_using()` and `submit_using()` settings; combining them is a configuration error. Those APIs remain available for manual writes and service-backed forms.

For example, using your application's native `Post` model and authorization helper:

```rust
use filament::forms::{Form, TextInput};
use filament::persistence::ModelPersistence;

use crate::models::{Post, authorize_post};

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
use filament::Context;
use filament::persistence::ModelPersistence;
use laravel::OrAbort;

use crate::models::{Post, User, authorize_post};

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

Every form's root `ModelPersistence` requires `authorize_using()`. Filament refuses access without it. The callback receives `Operation::Read`, `Create` or `Update` as needed. A root create or update denial prevents all descendant writes, including custom saves and deletion. `Read` allows loading records into state or callbacks, not writing them. Delegate to your application's policies or gates explicitly; Filament does not discover them or apply the root authorizer to child models. Keep the callback read-only, since it may run more than once.

`filament::persistence::Operation` describes persistence work, not a form's UI mode or a Laravel policy ability. `Read` applies when loading an edit form too; explicitly map each operation to the native policy method your application requires, such as `PostPolicy::view` or `PostPolicy::update`. `Create`, `Update` and `Delete` describe changes to each record, so one submission can require all three for different related records.

For workflows such as publishing, use a manual form's `submit_using()` handler or a component method with its own policy checks. A writing component method can change state without saving records. A custom `save_using()` callback still requires persistence authorization.

In authorization and save callbacks, `context.subject::<Post>()?` supplies the native existing record, or `None` during creation. A related mapping's `context.parent_subject::<Post>()?` supplies its immediate owner, including a newly saved parent. The root has no parent context. Asking for the wrong model type is a developer error. State remains untrusted input, separate from these records.

## Mapping allowed attributes

Pass a native column to a field constructor, such as `TextInput::new(Post::title)` or `Select::new(Post::category_id)`. It supplies the field's name and its typed native assignment in both directions. Custom fields can accept `impl Into<FieldName>` and pass it to `FieldBase::new()` to support the same constructors. String names remain available for data-only and manual forms; use `attribute(Post::title)` on a field only when its state name differs from its native attribute.

A string-only field in a persistent form is a helper, not a writable native attribute, even when its name matches a model column. It still participates in validation and submission, can select a dynamic schema, and reaches a custom `save_using()` callback unless excluded with `submitted(false)`. The native writer ignores it. Use the native descriptor constructor for attributes you intend to persist; Filament does not guess a native assignment from a string name.

Only declared fields are loaded and written by the native writer; Filament does not mass-assign arbitrary JSON. Layout `state_path()` settings nest the input source without changing the native attribute. `submitted(false)` still fills an attribute but excludes it from writes. Columns excluded from the validated submission stay unchanged on update. Primary-key writes and descriptors for a different model are rejected.

When the browser omits an editable field such as `TextInput::new(Post::title)`, Filament fills it from the authorized record. This applies both to fields present from the start and to fields that appear during editing, even if you submit before the next live update. A stored `null` counts as a value. The field's `fill_using()` callback and browser conversion run just as on initial display. A new record uses the field's default instead.

If a dynamic schema removes the field and later restores it, Filament keeps the edit the browser sends, including an explicit `null`. A value set by a hook or writing method takes precedence. In a relationship repeater, the record selector identifies the stored row even after reordering. Hidden and disabled fields keep their usual protections, and validation and submission callbacks still apply.

Model persistence uses the server schema that validation resolved, including per-item dynamic schemas. Helpers excluded with `submitted(false)` can select those schemas; projecting submitted values or transforming a field does not select a different write schema.

For an intentional name override:

```rust
use filament::forms::TextInput;

use crate::models::Post;

TextInput::new("headline")
    .attribute(Post::title)
    .required(true)
```

Use `value()` for a server-controlled column without adding it to form state:

```rust
use filament::Context;
use filament::persistence::ModelPersistence;
use laravel::OrAbort;

use crate::models::{Post, User, authorize_post};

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

Use `relationship()` on a layout with a `state_path()` for an owned singular record, or on a repeater for an owned collection. Pass the native relationship descriptor explicitly. Relationship components must have distinct state paths within each persistence scope, even when their keys differ.

For example, if your `Post` declares owned `metadata` and `comments` relationships:

```rust
use filament::forms::{Form, Repeater, TextInput};
use filament::persistence::ModelPersistence;
use filament::schemas::{Component, Section};

use crate::models::{Comment, Post, PostMetadata, authorize_post};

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

> [!WARNING]
> Removing an existing collection item requests its deletion when the form saves. Submitting an empty collection deletes all its existing records. These deletions use the root's write authorization, any configured child checks and the form's transaction.

For a mapped collection, the browser must send a list of distinct, valid item keys. A malformed list returns HTTP `422` on live updates and submissions, leaving the stored rows unchanged.

When a dynamic schema reveals a relationship repeater, Filament loads its existing records through the authorized relationship. It keeps edits to collections already in the form. If the browser submits before it receives the new repeater, Filament leaves that collection unchanged.

When `after_state_updated()` reveals the relationship again, Filament uses the browser's retained items, including their keys and edits. An empty list stays empty.

To change one item as you reveal the repeater, set its field by item key, for example `context.set("comments.mine.body", "Updated")`. Filament keeps the other items and their record selectors. A new key appends an item. If the browser has no list yet, the hook's changes apply to the loaded items instead.

Set `comments` itself only when you intend to replace the whole list. For example, `context.set("comments", serde_json::json!([]))` clears the repeater. Saving the empty list requests deletion of all its records.

If a hook switches an item to a different record and then edits a field in a nested repeater, the edit applies to the new record's loaded rows. Setting the nested repeater itself replaces those rows.

If a hidden helper repeater with `submitted(false)` shares the same state path, revealing the relationship repeater loads its rows and record selectors regardless of declaration order. Shared rows count once toward the form's `item_limit()` limit.

Give a visible helper a separate path if it can appear before the relationship repeater. The browser sends its current list, and submitting `[]` clears the relationship even when the empty list came from the helper.

Setting `subject()` on a surrounding layout or schema changes the subject available to callbacks. Filament still reads mapped attributes and relationships from the nearest mapped parent record or, if there is none, the form's root.

Ordinary owned relationships need no child `ModelPersistence` or authorizer: the authorized root owns their write boundary. Related records are always resolved through the native relationship, not a global model lookup. Related mappings cannot configure `record_using()` or `after_save()`.

The root authorization and automatic writes described here apply only to forms configured with `persistence()`. Beneath an application-resolved [passive subject](subjects#inheriting-and-overriding-context), `relationship()` may instead supply scoped related callback context without filling or saving state. Your resolver and manual handlers remain responsible for root access and all writes; Filament does not implicitly authorize them.

For additional child checks, server values or a custom save, pass a typed `Relationship` configuration instead of the bare native relation:

```rust
use filament::forms::{Repeater, TextInput};
use filament::persistence::{ModelPersistence, Relationship};

use crate::models::{Comment, Post, authorize_comment};

Repeater::new("comments")
    .relationship(Relationship::new(Post::comments)
        .persistence(ModelPersistence::<Comment>::new()
            .authorize_using(authorize_comment)))
    .schema([TextInput::new(Comment::body)])
```

The optional child authorizer receives its own `Read`, `Create`, `Update` and `Delete` operations, with `subject()` and `parent_subject()` supplying its model and immediate owner. It adds checks and can never bypass a root denial. You may omit it when configuring only child server values or `save_using()`. This permission is local to the owned relationship: reusing that `ModelPersistence` as a form root still requires explicit root authorization.

### Persisting item order

To retain row order after saving and reloading, configure an integer order column on the related persistence policy:

```rust
use filament::forms::{Repeater, TextInput};
use filament::persistence::{ModelPersistence, Relationship};

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Relationship::new(Post::comments)
        .persistence(ModelPersistence::<Comment>::new()
            .order_column(Comment::position)))
    .schema([TextInput::new(Comment::body)])
```

Add the integer `position` column to your related model and table. Filament writes positions starting at 1 in submitted order, after any collection submission transform, and loads by position with the primary key as a tie-breaker. You do not need a position field; submitted attributes and `value()` cannot override the assigned position.

A custom `save_using()` still receives the normal submitted data, then Filament writes its result's position inside the same transaction. Give the column a database default and mark the model field `#[default]` if your custom saver creates rows without setting it. Do not use an immediately checked unique constraint on positions: rows can temporarily share a position during a reorder.

Roots and singular relationships cannot configure an order column. Without an order column, collections load by primary key and reordering is not persisted.

### Saving and deleting related records

The submitted shape determines the write:

- A relationship path absent from the validated submission stays unchanged. When the browser omits a collection, Filament skips its submission callbacks and writes, even if the schema now includes it.
- A singular object creates or updates the owned record. Explicit `null` deletes it after `Delete` authorization.
- A collection is a list of objects. An item without `_record` (or with `null`) creates a record. An existing `_record` must select a native ID within this parent's relationship; duplicate or out-of-scope selectors fail. Existing rows omitted from the submitted list are individually authorized for deletion. An empty list deletes all existing rows after authorization.

> [!WARNING]
> `_record` is untrusted record identity, separate from a repeater's browser item key. `relationship()` enables identity automatically for collection items, including custom item fields using the public field builders. A state path or passive subject alone does not connect a component to a related record. Select relationship persistence is not provided.

Descendant callbacks receive the related model's context automatically. Existing item selectors resolve only through the authorized owning relationship, with any configured child `Read` check applied before callbacks can use the record. New items receive the child model with no record, and `parent_subject()` supplies the owner when it exists. You do not need to reproduce the relationship as a subject tree.

Do not nest a relationship component inside a plain collection without its own `relationship()`. Its items have no related owner, so Filament rejects that configuration.

The root and mapped related writes run in one native transaction on one database connection. A failure in a mapped write or authorization check rolls back that transaction. Use one connection for the whole tree. Resolved records must use their model's configured connection, or the application's default when none is configured; per-query connection overrides to another database are rejected. Belongs-to and many-to-many mappings are not supported.

When deleting an owned record, Filament recursively authorizes and deletes its mapped owned descendants before deleting their owner, in the same transaction. Database cascades and model hooks affecting records outside the mapped tree remain your application's responsibility, including authorization and any further cleanup.

### Deleting items with dynamic schemas

When an item is omitted, Filament rebuilds its schema from stored native values and field defaults, including `submitted(false)` helpers. Ancestor state remains readable. Choose dynamic descendant relationships from stored values and reproducible defaults, not browser-only or hook-only helpers that disappear when the item is removed.

Rebuilt schemas receive an item key and index, but these may be synthetic. Never use them to identify a persisted record or select its deletion schema. Hidden layouts and named slots do not skip descendant deletion or authorization.

During normal loading, Filament skips dynamic schemas inside a layout or repeater hidden by a fixed setting or server callback, except for [repeaters that opt into hidden submission](../schemas/overview#hiding-components). It still loads related rows and protected values for fixed children. A browser expression can reveal the content again, so Filament still resolves schemas hidden by expressions. Authorize subject lookups independently of visibility.

### Transforming collections before saving

Collection `submit_using()` callbacks may change or reorder items. Existing record selectors keep their validated schema. Items without a selector use the original new items' schemas in order. Preserve that correspondence when new items have different dynamic schemas: Filament cannot identify arbitrary reorderings of new items without record selectors.

Additional items resolve their schemas from their own values and defaults, with access to ancestor state. Their hidden and disabled fields need submission opt-ins directly on those fields; opt-ins on the containing repeater do not carry into the rebuilt schema. Transforms are trusted application code, so construct items whose values match their selected schemas.

### Conditioning singular relationship writes

Singular relationship layouts save submitted data by default. Set `relationship_condition(false)` to skip creating a missing owned record, or to delete an existing one through its normal `Delete` authorization and recursive owned-descendant deletion. The condition is separate from `relationship()` and does not configure collections.

Set `relationship_condition(true)` to restore unconditional create/update. Each call replaces the previous condition. Calling `relationship()` does not reset it.

<DynamicSetting language="rust" methods="relationship_condition()" expressions="server" />

For example, a helper excluded from writes can decide whether to keep metadata:

```rust
use filament::expression::state;
use filament::forms::{Form, TextInput};
use filament::persistence::ModelPersistence;
use filament::schemas::{Component, Section};

use crate::models::{Post, PostMetadata, authorize_post};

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

Conditions run after validation, before submission transforms or saving the owner, and can read helpers excluded with `submitted(false)`. `parent_subject()` is `None` when the owner is new; write authorization later receives the saved parent. Existing records keep their decisions through collection transforms. Additional items evaluate conditions from their own values and defaults, as with [dynamic schemas](#transforming-collections-before-saving). Excluded fields and collections remain excluded.

Expressions retain their normal readable-field boundary, even though this setting runs only on the server: a server-hidden driver field reads as `null` unless a non-server-hidden field shares its path. Use a callback reading `context.get()` or `context.get_string()` when the decision needs a server-only helper.

## Continuing after a save

Filament replaces the subject of the saved root and refills the form after a successful submission. `after_save()` runs after the transaction commits, with that root in `context.subject::<Post>()?`. Replacing the subject does not select the record for the next request.

<DynamicSetting language="rust" methods="after_save()" expressions="none" />

To keep editing a newly created record, open an edit URL that identifies it. On each request, use `record_using()` on the root `ModelPersistence` to look up the record within the user's allowed records and authorize it again. If you use `after_save()` to store the ID in the session instead, remember that tabs share a session. A single selection per user is only suitable when all tabs should edit the same record.

> [!WARNING]
> If the write commits but `after_save()` or reloading the form returns an error, Filament confirms the save without returning the record. For example, the user may be allowed to create a record but not read it. Reload the page before making more changes. Retrying a create operation could insert a second record.

Inside an enclosing transaction, `after_save()` waits for the outermost commit; rolling back discards it. If the hook returns an error after Filament has already built the response, Filament reports the error and keeps the successful response. Do not use the hook for database work that must be atomic with the mapped writes.

Return `Err` instead of panicking. A panic during reload or rendering, or in a hook deferred to an enclosing transaction, can produce a `500` after the database commits. A panic that aborts the process prevents any response. Check the stored record before retrying.

## Replacing the native write

Use `ModelPersistence::save_using()` for a custom write of one mapped model. Its callback receives `Context` and a deserialized input type, and must return the saved native model. Authorization, the surrounding transaction and mapped related writes still run. For a related create, preserve the owning native relationship; Filament checks that the returned record belongs to it.

<DynamicSetting language="rust" methods="save_using()" expressions="none" />

The custom callback receives submitted state, not an attribute-filtered write set. It replaces native attribute and server-`value()` assignment, so explicitly allow-list input and apply server-controlled values yourself. Keep database work on the transaction's native connection; external side effects are not rolled back.

## Deleting a root record

Model persistence does not delete the root. Implement root deletion as an explicit application action with its own scoped lookup, authorization, transaction and related-record policy. Removing a form, clearing its state or omitting it from a schema never requests root deletion.

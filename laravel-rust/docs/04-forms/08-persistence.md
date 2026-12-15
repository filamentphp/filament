---
title: Model persistence
---

## Introduction

Use `persistence()` to load and save a model's attributes from your fields and owned relationships. The `ModelPersistence` you pass names the model: without `record_using()` it creates a record, and with it, it updates the record it returns. Each form saves independently, even when two forms use the same model. Use a [subject](subjects) with manual handlers for plain structs. Model persistence needs Filament's `database` feature and a Laravel database driver, such as `database-sqlite`.

```rust
use filament::forms::{Form, TextInput};
use filament::persistence::ModelPersistence;

use crate::models::{Post, authorize_post};

Form::new("post")
    .persistence(ModelPersistence::<Post>::new()
        .authorize_using(authorize_post))
    .schema([TextInput::new(Post::title)
        .required(true)])
```

The root persistence requires `authorize_using()`. Its callback receives the `Context` and an `Operation`, such as your application's `async fn authorize_post(context: Context, operation: Operation) -> laravel::Result<()>`, and grants access by returning `Ok(())` and denies it by returning an error. Filament doesn't call your policies itself. The `Operation` is `Read` when loading, and `Create`, `Update` or `Delete` for each record a submission changes. Root permission covers the record's owned relationships too.

Persistence fills and submits the form, so you can't combine it with the form's `subject()`, `fill_using()` or `submit_using()`.

## Resolving and authorizing records

Use `record_using()` to resolve an existing root through a scoped query. For example, with the signed-in user's posts:

<DynamicSetting language="rust" methods="record_using() authorize_using()" expressions="none" />

```rust
use filament::Context;
use filament::persistence::ModelPersistence;
use laravel::OrAbort;

use crate::models::{Post, User, authorize_post};

#[laravel::query]
struct Selection {
    post: u64,
}

ModelPersistence::<Post>::new()
    .record_using(|context: Context| async move {
        let request = context.request();
        let user = request.user::<User>().await?.or_abort(401)?;
        let selection: Selection = request.query().await?;

        Post::query()
            .filter(Post::user_id.eq(user.id))
            .find_or_fail(selection.post)
            .await
    })
    .authorize_using(authorize_post)
```

Open this page with a query such as `/admin/posts?post=123`. The lookup and read authorization run on each request, and a missing or denied record keeps its status instead of becoming a creation form. Callbacks read the record with `context.subject::<Post>()?`, or `None` when creating.

## Mapping allowed attributes

Pass a model column to a field's constructor, such as `TextInput::new(Post::title)`, to read and write that attribute. A field with a string name isn't written, even when it matches a column. Use `attribute()` when the field's name differs, such as `TextInput::new("headline").attribute(Post::title)`. A section's `state_path()` nests the form's state without changing the attribute. Filament writes only mapped fields, never the whole submitted object.

When a schema callback adds a field, the field starts with the record's stored value, or its default for a new record. Use `submitted(false)` to load a field without writing it.

You may set an attribute from the server, without a field, using the `value()` method. It overrides any submitted value for the same attribute:

```rust
use filament::Context;
use filament::persistence::ModelPersistence;
use laravel::OrAbort;

use crate::models::{Post, User};

ModelPersistence::<Post>::new()
    .value(Post::user_id, |context: Context| async move {
        Ok(context.request().user::<User>().await?.or_abort(401)?.id)
    })
```

<DynamicSetting language="rust" methods="value()" expressions="server" />

## Saving owned relationships

You may load and save a has-many relationship's records using a repeater's `relationship()` method, passing the model's relationship:

```rust
use filament::forms::{Repeater, TextInput};

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .schema([TextInput::new(Comment::body)
        .required(true)])
```

For a has-one relationship, call `relationship(Post::metadata)` on a section. Its fields read and write the related record's attributes, and the section needs a `state_path()`, such as `state_path("metadata")`.

The relationship must be a `#[has_one]` or `#[has_many]` field of the model. The form around it needs root persistence, or the relationship only gives callbacks the related records without saving them.

> [!WARNING]
> Submitting an empty repeater deletes all its records.

### Authorizing related records

You may add authorization for the related records by passing a `Relationship` with its own `ModelPersistence` to `relationship()`. It can only restrict what the root's authorization allows:

```rust
use filament::forms::Repeater;
use filament::persistence::{ModelPersistence, Relationship};

use crate::models::{Comment, Post, authorize_comment};

Repeater::new("comments")
    .relationship(Relationship::new(Post::comments)
        .persistence(ModelPersistence::<Comment>::new()
            .authorize_using(authorize_comment)))
```

The same `ModelPersistence` accepts `value()` and `save_using()` for the related records.

### Making a singular relationship optional

You may pass a condition to a section's `relationship_condition()` method to choose whether its record should exist. When it's false, Filament doesn't create the record, or deletes the existing one:

```rust
use filament::expression::state;
use filament::forms::TextInput;
use filament::schemas::Section;

use crate::models::{Post, PostMetadata};

Section::new("Metadata")
    .state_path("metadata")
    .relationship(Post::metadata)
    .relationship_condition(state("metadata.summary").is_filled())
    .schema([TextInput::new(PostMetadata::summary)])
```

The condition accepts a boolean, a closure or an expression, which only the server evaluates. Repeaters don't accept a condition.

### Removing related records

The submitted values decide which related records Filament saves or deletes:

- A related record whose path isn't submitted stays unchanged.
- A section's `null` value deletes its record.
- Repeater items that are left out of the submitted list delete their records.

Each deletion is authorized first. Use `submitted(false)` on a repeater to show its records without saving them.

### Saving related row order

You may save the order of a repeater's records to an integer column using the repeater's [`order_column()`](repeater#reordering-items-in-a-relationship) method:

```rust
use filament::forms::{Repeater, TextInput};

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .order_column(Comment::position)
    .schema([TextInput::new(Comment::body)])
```

Filament writes positions from `1` in the submitted order, and loads the records in that order. Without an order column, the records load by primary key and reordering isn't saved.

### Keeping writes in one transaction

Filament saves the record and its relationships in one database transaction, so a failed write or denied authorization rolls back the others. Changes outside the database, such as emails, aren't rolled back.

### Resolving dynamic schemas when deleting records

When it deletes a repeater item, Filament works out the item's schema from its stored attributes and defaults, so it can delete the item's own relationships. Choose an item's schema from its stored values, not from values only a hook sets.

## Continuing after a save

After a save, the form fills from the saved record. You may run code once the transaction commits using the `after_save()` method:

<DynamicSetting language="rust" methods="after_save()" expressions="none" />

```rust
use filament::Context;
use filament::persistence::ModelPersistence;

use crate::models::Post;

ModelPersistence::<Post>::new()
    .after_save(|context: Context| async move {
        let _post = context.subject::<Post>()?;
        // ...

        Ok(())
    })
```

The saved record lasts for the current request only. To keep editing a new record, open a URL that identifies it, such as `/admin/posts?post=123`.

> [!WARNING]
> If loading the saved record or `after_save()` fails, the write has already committed. Filament reports the error and tells the browser the save succeeded, so don't retry it.

## Replacing the native write

You may replace how Filament writes a record's attributes using the `save_using()` method. It receives the `Context` and the submitted values decoded into your type, and returns the saved model. Authorization, the transaction and relationship writes still run:

<DynamicSetting language="rust" methods="save_using()" expressions="none" />

```rust
use filament::Context;
use filament::persistence::ModelPersistence;
use laravel::OrAbort;
use serde::Deserialize;

use crate::models::{Post, User};

#[derive(Deserialize)]
struct PostInput {
    title: String,
    slug: String,
}

ModelPersistence::<Post>::new()
    .save_using(|context: Context, input: PostInput| async move {
        if let Some(post) = context.subject::<Post>()? {
            let mut post = Post::clone(&post);
            post.update().title(input.title).await?;

            return Ok(post);
        }

        let user = context.request().user::<User>().await?.or_abort(401)?;

        Post::query()
            .create()
            .user_id(user.id)
            .title(input.title)
            .slug(input.slug)
            .await
    })
```

The input holds every submitted value, so write only the attributes you allow.

## Deleting a root record

Persistence never deletes the form's own record. Delete it from an [action](../actions/overview) that looks up and authorizes the record itself.

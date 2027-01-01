---
title: Model persistence
---

## Introduction

You may load and save a model's attributes and relationships using the `persistence()` method. The `ModelPersistence` you pass names the model, and the form's `subject()` supplies the record: without one it creates a record, and with one that resolves a saved record, it updates that record. For plain structs, use a [subject](subjects) with your own handlers.

Model persistence needs Filament's `database` feature and a Laravel database driver, such as `database-sqlite`.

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

The root persistence requires `authorize_using()`, whose callback receives the `Context` and an `Operation`, grants access by returning `Ok(())`, and covers the record's owned relationships too. The `Operation` is `Read` when loading, and `Create`, `Update` or `Delete` for each record a submission changes.

For [tenant-scoped models](../panels/tenancy#scoping-models-to-the-current-tenant), Filament also checks ownership and associates new records with the current tenant.

Persistence fills and submits the form, so you can't combine it with the form's `fill_using()` or `submit_using()`.

## Resolving and authorizing records

Use `subject()` to resolve an existing root through a scoped query. For example, with the signed-in user's posts:

<DynamicSetting language="rust" methods="authorize_using()" expressions="none" />

```rust
use filament::forms::Form;
use filament::persistence::ModelPersistence;
use filament::Subject;
use laravel::OrAbort;

use crate::models::{Post, User, authorize_post};

#[laravel::query]
struct Selection {
    post: u64,
}

Form::new("post")
    .subject(Subject::of::<Post>().resolve_using(|context| async move {
        let request = context.request();
        let user = request.user::<User>().await?.or_abort(401)?;
        let selection: Selection = request.query().await?;

        Post::query()
            .filter(Post::user_id.eq(user.id))
            .find_or_fail(selection.post)
            .await
    }))
    .persistence(ModelPersistence::<Post>::new()
        .authorize_using(authorize_post))
    .protect_against_conflicts(true)
```

Open this page with a query such as `/admin/posts?post=123`. A missing or denied record keeps its status. Callbacks read the record with `context.subject::<Post>()?`, or `None` when creating.

Check ownership in `authorize_using()` too. With conflict protection enabled, Filament checks read and update access on the locked record without repeating your scoped query.

## Resolving concurrent edits

Use `protect_against_conflicts(true)` on a form with `ModelPersistence` to check for conflicting edits, including in a modal. This is off by default. Pass `false` to turn it off again.

Conflict protection requires an ordinary form. You can't combine it with `submit_directly(true)`.

If your form saves through `submit_using()` instead, see [protecting manual edits](subjects#protecting-manual-edits).

Protection applies when editing an existing record. You don't need a timestamp column or live updates.

When you save, Filament compares your draft with the values you opened and the values now in the database. If you edit the title and someone else edits the summary, Filament saves both changes.

If you both change the same field to different values, Filament saves nothing. Choose which values to keep, then save again. Filament checks the choices against the latest values and validates the combined changes before writing.

Filament only shows values you can still read. If the record disappears, you lose access or you switch accounts before saving, Filament removes the editor and prevents further saves.

Filament matches owned repeater items by record key, even after reordering. If someone edits an item you remove, or you make incompatible changes to the list, open the latest version in another tab and reapply the edits you want to keep.

### Refreshing untouched fields

Use a [refresh action](../actions/overview#refreshing-a-form) or enable [real-time updates](../schemas/realtime#refreshing-an-edit-form) on the protected form. Filament resolves the subject again and fills the form from its persistence mapping without submitting, validating or running pending field hooks.

Filament keeps edits, including cleared fields and changes made during the refresh. Only values the form adopts become the starting point for the next comparison.

### Distinguishing records that reuse a key

If your application reuses primary keys, use `generation_using()` on the root or related persistence to identify each lifetime of a record. Return a string or integer that changes on recreation or restoration and stays the same on ordinary updates:

```rust
use filament::persistence::ModelPersistence;
use laravel::model::model;

#[model]
struct Post {
    id: u64,
    generation: u64,
}

ModelPersistence::<Post>::new()
    .generation_using(|post| post.generation)
```

Without a generation, Filament treats a record with the same key as the same record.

## Mapping allowed attributes

Pass a model column to a field's constructor, such as `TextInput::new(Post::title)`, to read and write that attribute. A field with a string name isn't written, even when it matches a column. Use `attribute()` when the field's name differs, such as `TextInput::new("headline").attribute(Post::title)`. A section's `state_path()` doesn't change the attribute, and Filament writes only mapped fields.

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

## Linking existing records

Use a [relationship select](select#integrating-with-a-model-relationship) to choose an author or several tags, or a [relationship checkbox list](checkbox-list#integrating-with-a-model-relationship) to check a user's roles. Filament saves the foreign key or pivot rows in the same transaction as the parent. Removing a choice never deletes the related record.

## Saving linked records

To edit a customer's details on an order form, pass the order's `#[belongs_to]` relationship to `relationship()` on a section or another layout. Authorize reading, creating and updating the customer separately, even when the user can edit the order:

```rust
use filament::forms::TextInput;
use filament::persistence::ModelPersistence;
use filament::schemas::Section;
use laravel::model::{BelongsTo, model};
use laravel::OrAbort;

use crate::models::User;

#[model]
struct Customer {
    id: u64,
    name: String,
    email: String,
}

#[model]
struct Order {
    id: u64,
    customer_id: Option<u64>,
    #[belongs_to]
    customer: BelongsTo<Option<Customer>>,
}

let customers = ModelPersistence::<Customer>::new()
    .authorize_using(|context, _| async move {
        let user = context.request().user::<User>().await?.or_abort(401)?;

        user.is_admin.then_some(()).or_abort(403)
    });

Section::new("Customer")
    .relationship(Order::customer)
    .relationship_persistence(customers)
    .schema([
        TextInput::new(Customer::name),
        TextInput::new(Customer::email)
            .email(),
    ])
```

Use the layout on a form with `persistence()` or in a resource's create or edit form.

Filament saves the order first, then updates its customer or creates one and saves the link on the order. Make `customer_id` nullable and use the same database connection for both models so a failed write or denied permission rolls back the whole save.

Filament ignores changes to a hidden, disabled or omitted section. If the order already has a link but the customer can't be found or is outside the current tenant, Filament ignores the section's changes and keeps the link. An authorization denial fails the request.

### Making a linked record optional

To link a customer only when the name is filled, call `relationship_condition(state("customer.name").is_filled())` on the section. A false condition or a `null` value for the entire section clears the link without creating or deleting a customer.

### Creating a polymorphic record

For a `#[morph_to]` relationship, make both `customer_id` and `customer_type` nullable. Pass an authorized `ModelPersistence` for each variant of the morph enum, up to 16 variants.

For each shared field, pass a tuple of columns with the same name, one per model. For example, `TextInput::new((User::name, Organization::name))` edits the name on either type of customer.

Use `relationship_related_model(MorphType::<Customer>::of::<Organization>())` to create an organization, or choose the model from form state. For example, place `Checkbox::new("is_company").submitted(false)` alongside the section to choose the type without saving the checkbox on the order:

```rust
use filament::Context;
use filament::forms::TextInput;
use filament::persistence::ModelPersistence;
use filament::schemas::Section;
use laravel::model::{MorphTo, MorphType, model, morph};

use crate::models::{Organization, User};

#[morph]
enum Customer {
    User(User),
    Organization(Organization),
}

#[model]
struct Order {
    id: u64,
    customer_id: Option<u64>,
    customer_type: Option<MorphType<Customer>>,
    #[morph_to]
    customer: MorphTo<Option<Customer>>,
}

fn customer_section(people: ModelPersistence<User>, companies: ModelPersistence<Organization>) -> Section {
    Section::new("Customer")
        .relationship(Order::customer)
        .relationship_persistence((people, companies))
        .relationship_related_model(|context: Context| async move {
            Ok(if context.get("is_company") == true {
                MorphType::<Customer>::of::<Organization>()
            } else {
                MorphType::<Customer>::of::<User>()
            })
        })
        .schema([TextInput::new((User::name, Organization::name))])
}
```

<DynamicSetting language="rust" methods="relationship_related_model()" expressions="server" />

Filament always edits an existing customer using its stored type. To leave a missing customer unlinked, omit `relationship_related_model()`, return `Ok(None::<MorphType<Customer>>)` from its callback, or call `without_relationship_related_model()`.

## Saving owned relationships

You may load and save a has-many or morph-many relationship's records using a repeater's `relationship()` method, passing the model's relationship:

```rust
use filament::forms::{Repeater, TextInput};

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .schema([TextInput::new(Comment::body)
        .required(true)])
```

For a has-one or morph-one relationship, call `relationship(Post::metadata)` on a section. Its fields read and write the related record's attributes, and its state path defaults to the relationship's name. A form has no `relationship()` of its own: it starts a fresh state boundary, so put the relationship on a section inside it.

The relationship must be a `#[has_one]`, `#[has_many]`, `#[morph_one]` or `#[morph_many]` field of the model. The form around it needs root persistence, or the relationship only gives callbacks the related records without saving them.

For a morph-one or morph-many relationship, Filament sets the related record's type and key columns, such as `addressable_type` and `addressable_id`, when it creates the record, and refuses a save that would move the record to another parent.

> [!WARNING]
> Submitting an empty repeater deletes all its records.

Permission to save the main record covers the relationship. Each item holds its record's key in `_record`, which is untrusted input, so Filament looks it up through the relationship. If a hook switches an item to a different record, replace the whole item, since changing only `_record` could save its other values to the wrong record.

### Authorizing related records

You may add authorization for the related records by passing a `ModelPersistence` to `relationship_persistence()`. It can only restrict what the root's authorization allows:

```rust
use filament::forms::Repeater;
use filament::persistence::ModelPersistence;

use crate::models::{Comment, Post, authorize_comment};

Repeater::new("comments")
    .relationship(Post::comments)
    .relationship_persistence(ModelPersistence::<Comment>::new()
        .authorize_using(authorize_comment))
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

You may save the order of a repeater's records to an integer column using the repeater's `order_column()` method:

```rust
use filament::forms::{Repeater, TextInput};

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .order_column(Comment::position)
    .schema([TextInput::new(Comment::body)])
```

Filament writes positions from `1` in the submitted order, and loads the records in that order. Without an order column, records load in the order of the relationship's query, then by primary key, and reordering isn't saved.

When saving a relationship, Filament checks `deletable()` against each removed item's stored data. With an `order_column()`, it also rejects changes to the relative order of saved items when `reorderable()` returns `false`.

### Editing pivot records

The repeater saves its items to the related model, not to the pivot table, so it can't use a `#[belongs_to_many]` relationship. To edit each row of a pivot table as an item, use a `#[has_many]` relationship to a pivot model, such as an `order_products` relationship on an `Order` model.

The pivot model needs its own primary key column, such as `id`, so Filament can tell which rows to create, update and delete.

Then use that relationship with the repeater:

```rust
use filament::forms::{Repeater, TextInput};

use crate::models::{Order, OrderProduct};

Repeater::new("order_products")
    .relationship(Order::order_products)
    .schema([
        TextInput::new(OrderProduct::product_id)
            .integer()
            .required(true),
        TextInput::new(OrderProduct::quantity)
            .integer()
            .required(true),
    ])
```

### Mutating related item data before filling the field

You may mutate the data for a related item before it is filled into the field using the `mutate_data_before_fill_using()` method. It receives the item's data and returns the modified data:

```rust
use filament::forms::{Repeater, TextInput};
use filament::persistence::ModelPersistence;
use serde_json::Value;

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .relationship_persistence(ModelPersistence::<Comment>::new()
        .mutate_data_before_fill_using(|_, mut data| async move {
            let body = data["body"].as_str().unwrap_or_default().trim().to_owned();
            data.insert("body".to_owned(), Value::String(body));

            Ok(data)
        }))
    .schema([TextInput::new(Comment::body)])
```

### Mutating related item data before creating

You may mutate the data for a new related item before it is created using the `mutate_data_before_create_using()` method. It runs once the creation is authorized, receives the item's data and returns the data to write:

```rust
use filament::forms::{Repeater, TextInput};
use filament::persistence::ModelPersistence;
use serde_json::Value;

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .relationship_persistence(ModelPersistence::<Comment>::new()
        .mutate_data_before_create_using(|_, mut data| async move {
            let body = data["body"].as_str().unwrap_or_default().trim().to_owned();
            data.insert("body".to_owned(), Value::String(body));

            Ok(data)
        }))
    .schema([TextInput::new(Comment::body)])
```

### Mutating related item data before saving

You may mutate the data for an existing related item before it is saved using the `mutate_data_before_save_using()` method. It runs once the update is authorized, with the record in `context.subject()`, receives the item's data and returns the data to write:

```rust
use filament::forms::{Repeater, TextInput};
use filament::persistence::ModelPersistence;
use serde_json::Value;

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .relationship_persistence(ModelPersistence::<Comment>::new()
        .mutate_data_before_save_using(|_, mut data| async move {
            let body = data["body"].as_str().unwrap_or_default().trim().to_owned();
            data.insert("body".to_owned(), Value::String(body));

            Ok(data)
        }))
    .schema([TextInput::new(Comment::body)])
```

### Running code after creating a related item

You may run code after a new related item is created using the `after_create()` method. It receives the data that created the record, with the record in `context.subject()`:

```rust
use filament::forms::{Repeater, TextInput};
use filament::persistence::ModelPersistence;

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .relationship_persistence(ModelPersistence::<Comment>::new()
        .after_create(|context, _data| async move {
            let _comment = context.subject::<Comment>()?;
            // ...

            Ok(())
        }))
    .schema([TextInput::new(Comment::body)])
```

`after_create()`, `after_update()` and `after_delete()` run inside the save transaction. If a hook or a later write fails, the entire save rolls back, including database writes the hooks made on the same connection. Use [`after_save()`](#continuing-after-a-save) for work that should only run after commit.

### Running code after updating a related item

You may run code after an existing related item is updated using the `after_update()` method. It receives the data that updated the record, with the record in `context.subject()`:

```rust
use filament::forms::{Repeater, TextInput};
use filament::persistence::ModelPersistence;

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .relationship_persistence(ModelPersistence::<Comment>::new()
        .after_update(|context, _data| async move {
            let _comment = context.subject::<Comment>()?;
            // ...

            Ok(())
        }))
    .schema([TextInput::new(Comment::body)])
```

### Running code after deleting a related item

You may run code after a related item is deleted using the `after_delete()` method. The deleted record is in `context.subject()`, whose attributes you can still read:

```rust
use filament::forms::{Repeater, TextInput};
use filament::persistence::ModelPersistence;
use laravel::db::{self, values};

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .relationship_persistence(ModelPersistence::<Comment>::new()
        .after_delete(|context| async move {
            let comment = context.subject::<Comment>()?.expect("deleted comment");
            db::table("deleted_comments")
                .insert(values! { comment_id: comment.id })
                .await?;

            Ok(())
        }))
    .schema([TextInput::new(Comment::body)])
```

### Modifying the related records query

You may limit which related records the repeater loads using the `modify_query_using()` method. It receives the relationship's query builder and returns it:

```rust
use filament::forms::{Repeater, TextInput};
use filament::persistence::ModelPersistence;

use crate::models::{Comment, Post};

Repeater::new("ranked_comments")
    .relationship(Post::comments)
    .relationship_persistence(ModelPersistence::<Comment>::new()
        .modify_query_using(|query| query.filter(Comment::position.gt(0))))
    .schema([TextInput::new(Comment::body)])
```

The repeater only loads, selects and deletes records matching the query. When Filament deletes a parent record, it ignores the repeater's filters for its children but still applies [tenant scoping](../panels/tenancy#scoping-models-to-the-current-tenant).

### Modifying related records after retrieval

You may filter or reorder the related records after they are retrieved using the `modify_records_using()` method. It receives the loaded records and returns the records to fill the repeater with:

```rust
use std::cmp::Reverse;

use filament::forms::{Repeater, TextInput};
use filament::persistence::ModelPersistence;

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .relationship_persistence(ModelPersistence::<Comment>::new()
        .modify_records_using(|mut records: Vec<Comment>| {
            records.sort_by_key(|comment| Reverse(comment.position));

            records
        }))
    .schema([TextInput::new(Comment::body)])
```

Saving only deletes removed items whose records this callback returns, so two repeaters can split one relationship between them.

For a tenant-scoped model, the callback receives only the current tenant's matching records. Returning an ID outside that set results in a `404`.

### Keeping writes in one transaction

Filament saves the record and its relationships in one database transaction, so a failed write or denied authorization rolls back the others. Changes outside the database, such as emails, aren't rolled back.

### Resolving dynamic schemas when deleting records

When it deletes a repeater item, Filament works out the item's schema from its stored attributes and defaults, so it can delete the item's own relationships. Choose an item's schema from its stored values, not from values only a hook sets.

If Filament can't check a nested record's relationships without running a hidden schema callback, it refuses to delete the parent item. Use a fixed schema for the nested record if users need to delete the parent while that relationship is hidden.

## Continuing after a save

After a save, an ordinary form fills from the saved record. A [direct submission](../panels/pages#submitting-a-form-directly) redirects instead.

Use `after_save()` on the root mapping only, not on a relationship, to run code once the transaction commits, such as clearing a cached list of recent posts:

<DynamicSetting language="rust" methods="after_save()" expressions="none" />

```rust
use filament::persistence::ModelPersistence;
use laravel::cache;

use crate::models::Post;

ModelPersistence::<Post>::new()
    .after_save(|_| async {
        cache::forget("posts.recent").await?;

        Ok(())
    })
```

The saved record lasts for the current request only. To keep editing a new record, open a URL that identifies it, such as `/admin/posts?post=123`.

> [!WARNING]
> If loading the saved record or `after_save()` fails, the write has already committed. Don't retry it. An ordinary form reports a successful save without reloading, while a direct submission may return an error instead of redirecting.

## Replacing the native write

You may replace how Filament writes a record's attributes using the `save_using()` method. It receives the `Context` and the submitted values decoded into your type, and returns the saved model. Authorization, the transaction and relationship writes still run:

<DynamicSetting language="rust" methods="save_using()" expressions="none" />

```rust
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
    .save_using(|context, input: PostInput| async move {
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

The input holds every submitted value, so write only the attributes you allow. `save_using()` also replaces the `value()` assignments, so apply server-controlled values yourself.

With conflict protection enabled, `save_using()` receives the merged values after the usual submission transformations. Update the supplied record on the same connection and return it. If a transformation loses information, such as rounding a price for display, keep the original value from the record when the displayed value hasn't changed.

If you make additional writes, check for conflicts atomically with each write yourself, even in the same transaction.

### Replacing the insert of a new record

You may replace only the insert of a new record using the `create_using()` method. It receives the `Context` and the create builder, which already holds the mapped attributes, `value()` assignments and owning relationship, and returns the created model. Use it to set a column that can't be form state, such as a password hash:

```rust
use filament::persistence::ModelPersistence;
use laravel::OrAbort;

use crate::models::User;

ModelPersistence::<User>::new()
    .create_using(|context, create| async move {
        let password = context.get_string("password").or_abort(422)?;

        create.set(User::password, password).await
    })
```

<DynamicSetting language="rust" methods="create_using()" expressions="none" />

Updates still use the native write, and `save_using()` takes precedence over `create_using()`. Related records can't use `create_using()`.

## Deleting a root record

Persistence never deletes the form's own record. Delete it from an [action](../actions/overview) that looks up and authorizes the record itself.

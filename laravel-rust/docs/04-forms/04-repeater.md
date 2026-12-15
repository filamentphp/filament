---
title: Repeater
---

## Introduction

The repeater component holds an ordered list of items with the same fields:

```rust
use filament::forms::{Repeater, Select, TextInput};

Repeater::new("members")
    .schema((
        TextInput::new("name")
            .required(true),
        Select::new("role")
            .options([
                ("member", "Member"),
                ("administrator", "Administrator"),
                ("owner", "Owner"),
            ])
            .required(true),
    ))
    .columns(2)
```

Use [`columns()` and `gap()`](../schemas/layouts#grid-system) to arrange the fields inside each item. You can nest repeaters and place sections or custom components inside each item. Use a [repeatable entry](../infolists/repeatable-entry) to display a read-only list, including a [preview of the repeater](../infolists/repeatable-entry#previewing-a-repeater).

The form's [`fill_using()`](overview#filling-a-form) loads a list of objects, and its `submit_using()` receives the items as a list in their current order, such as into a `Vec` of a `Deserialize` struct. A repeater's own `fill_using()` receives its raw value before items get keys, and its `submit_using()` receives the ordered list after its fields' submission transformations.

A [hook](live-updates#running-a-hook-when-a-field-changes) may set the repeater's value to a list of item values, which get keys as a fill's do, such as `context.set("members", json!([{ "name": "Ada Lovelace" }]))`. An object of item values keeps its keys, in its order.

### Choosing each item's fields

Pass a closure to `schema()` to choose fields from the current item's values. Make controlling fields live to show changes immediately:

```rust
use filament::Context;
use filament::forms::{Repeater, TextInput};
use filament::schemas::Component;

Repeater::new("contacts")
    .schema(|context: Context| async move {
        Ok(vec![
            Component::from(TextInput::new("kind")
                .default("person")
                .live(true)),
            if context.get_string("kind").as_deref() == Some("company") {
                TextInput::new("company_name")
                    .required(true)
                    .into()
            } else {
                TextInput::new("name")
                    .required(true)
                    .into()
            },
        ])
    })
```

In the closure, `context.get()` reads fields inside the current item, and `context.item_key()` and `context.item_index()` return the item's key and position. Return a `Schema` to vary the columns or gap by item. Keep the closure read-only, since users choose the fields through browser state.

## Setting default items

The repeater starts with one empty item when the form has no value for it. To start with another number of empty items, pass it to `default_items()`:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .default_items(3)
```

<DynamicSetting language="rust" methods="default_items()" expressions="none" />

You may pass the starting items to `default()` instead, such as `default(json!([{ "name": "Dan Harrin" }]))`. Each item fills its fields' defaults for the values it doesn't set. `default()` and `default_items()` replace each other.

## Adding items

An action button is displayed below the repeater to allow the user to add a new item.

### Setting the add action button's label

The add button's label is "Add to" followed by the repeater's label. You may set another using the `add_action_label()` method:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .add_action_label("Add member")
```

<DynamicSetting language="rust" methods="add_action_label()" expressions="browser" />

### Aligning the add action button

By default, the add action is aligned in the center. You may adjust this using the `add_action_alignment()` method, passing `Alignment::Start` or `Alignment::End`:

```rust
use filament::Alignment;
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .add_action_alignment(Alignment::Start)
```

<DynamicSetting language="rust" methods="add_action_alignment()" expressions="browser" />

### Preventing the user from adding items

You may prevent the user from adding items through the built-in add action using `addable(false)`:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .addable(false)
```

<DynamicSetting language="rust" methods="addable()" expressions="browser" />

`addable()`, `deletable()`, `cloneable()` and `reorderable()` control the repeater's buttons. To limit the number of submitted items, use [`min_items()` and `max_items()`](#number-of-items-validation).

### Adding items between others

You may let the user add an item between two others using `add_between()`, which shows a button between each pair of items. Its label is "Insert between" until you set another using `add_between_action_label()`:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .add_between(true)
    .add_between_action_label("Add a member here")
```

<DynamicSetting language="rust" methods="add_between() add_between_action_label()" expressions="browser" />

Adding between items needs `addable()` too.

## Deleting items

An action button is displayed on each item to allow the user to delete it.

### Preventing the user from deleting items

You may prevent the user from deleting items from the repeater using `deletable(false)`:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .deletable(false)
```

<DynamicSetting language="rust" methods="deletable()" expressions="browser" />

`deletable()` is evaluated for each item, so `context.get()` reads that item's fields:

```rust
use filament::Context;
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([
        TextInput::new("name"),
        TextInput::new("role"),
    ])
    .deletable(|context: Context| async move {
        Ok(context.get_string("role").as_deref() != Some("owner"))
    })
```

## Reordering items

Each item has a handle to drag it to a new position, which also works with the keyboard. Each item also has move buttons for screen readers, which [reordering with buttons](#reordering-items-with-buttons) shows.

### Preventing the user from reordering items

You may prevent the user from reordering items from the repeater using `reorderable(false)`:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .reorderable(false)
```

<DynamicSetting language="rust" methods="reorderable()" expressions="browser" />

### Reordering items with buttons

You may use `reorderable_with_buttons()` to display move up and move down buttons:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .reorderable_with_buttons(true)
```

<DynamicSetting language="rust" methods="reorderable_with_buttons()" expressions="browser" />

### Preventing reordering with drag and drop

You may use `reorderable_with_drag_and_drop(false)` to prevent items from being ordered with drag and drop:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .reorderable_with_drag_and_drop(false)
```

<DynamicSetting language="rust" methods="reorderable_with_drag_and_drop()" expressions="browser" />

This also removes the move buttons for screen readers, but not those from `reorderable_with_buttons()`. To prevent all reordering, use `reorderable(false)`.

## Collapsing items

The repeater may be `collapsible()` to optionally hide content in long forms:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("qualifications")
    .schema([TextInput::new("name")])
    .collapsible(true)
```

You may also collapse all items by default, which makes them collapsible too:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("qualifications")
    .schema([TextInput::new("name")])
    .collapsed(true)
```

<DynamicSetting language="rust" methods="collapsible() collapsed()" expressions="browser" />

Collapsed items are still validated and submitted.

## Cloning items

You may allow repeater items to be duplicated using the `cloneable()` method:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("qualifications")
    .schema([TextInput::new("name")])
    .cloneable(true)
```

<DynamicSetting language="rust" methods="cloneable()" expressions="browser" />

Like `deletable()`, `cloneable()` is evaluated for each item. Items of a [relationship](#integrating-with-an-eloquent-relationship) can't be cloned.

## Integrating with an Eloquent relationship

You may use the `relationship()` method to load and save the items through an owned collection relationship when the form uses [persistence](persistence#saving-owned-relationships):

```rust
use filament::forms::{Repeater, TextInput};

use crate::models::{Post, PostNote};

Repeater::new("notes")
    .relationship(Post::notes)
    .schema([TextInput::new(PostNote::body)])
```

Permission to save the main record covers the relationship. Each item holds its record's key in `_record`, which is untrusted input, so Filament looks it up through the relationship. If a hook switches an item to a different record, replace the whole item, since changing only `_record` could save its other values to the wrong record.

> [!WARNING]
> Removing an existing item deletes its record when the form is saved. Submitting an empty list deletes all the relationship's records.

To customize how the related records are loaded and saved, pass a `ModelPersistence` to `relationship_persistence()`:

```rust
use filament::forms::{Repeater, TextInput};
use filament::persistence::ModelPersistence;

use crate::models::{Comment, Post, authorize_comment};

Repeater::new("comments")
    .relationship(Post::comments)
    .relationship_persistence(ModelPersistence::<Comment>::new()
        .authorize_using(authorize_comment))
    .schema([TextInput::new(Comment::body)])
```

For manual forms, `record_identity(true)` carries each item's `_record` without loading or saving the relationship. Your handlers must resolve and authorize those selectors themselves.

### Integrating with a `BelongsToMany` Eloquent relationship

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

### Reordering items in a relationship

By default, relationship items can't be reordered, because the related model needs a column to store their order. To enable reordering, use the `order_column()` method, passing in an integer column on your related model:

```rust
use filament::forms::{Repeater, TextInput};

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .schema([TextInput::new(Comment::body)])
    .order_column(Comment::position)
```

See [saving related row order](persistence#saving-related-row-order) for how positions are written.

When saving a relationship, Filament checks `deletable()` against each removed item's stored data. With an `order_column()`, it also rejects changes to the relative order of saved items when `reorderable()` returns `false`.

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
use filament::Context;
use filament::forms::{Repeater, TextInput};
use filament::persistence::ModelPersistence;

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .relationship_persistence(ModelPersistence::<Comment>::new()
        .after_create(|context: Context, _data| async move {
            let _comment = context.subject::<Comment>()?;
            // ...

            Ok(())
        }))
    .schema([TextInput::new(Comment::body)])
```

`after_create()`, `after_update()` and `after_delete()` run once the save's transaction commits, like [`after_save()`](persistence#continuing-after-a-save).

### Running code after updating a related item

You may run code after an existing related item is updated using the `after_update()` method. It receives the data that updated the record, with the record in `context.subject()`:

```rust
use filament::Context;
use filament::forms::{Repeater, TextInput};
use filament::persistence::ModelPersistence;

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .relationship_persistence(ModelPersistence::<Comment>::new()
        .after_update(|context: Context, _data| async move {
            let _comment = context.subject::<Comment>()?;
            // ...

            Ok(())
        }))
    .schema([TextInput::new(Comment::body)])
```

### Running code after deleting a related item

You may run code after a related item is deleted using the `after_delete()` method. The deleted record is in `context.subject()`, whose attributes you can still read:

```rust
use filament::Context;
use filament::forms::{Repeater, TextInput};
use filament::persistence::ModelPersistence;

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .relationship_persistence(ModelPersistence::<Comment>::new()
        .after_delete(|context: Context| async move {
            let _comment = context.subject::<Comment>()?;
            // ...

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

Records outside the query are never loaded, selected or deleted by the repeater.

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

## Grid layout

You may organize repeater items into columns by using the `grid()` method:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("qualifications")
    .schema([TextInput::new("name")])
    .grid(2)
```

<DynamicSetting language="rust" methods="grid()" expressions="none" />

This method accepts the same values as the [`columns()` method](../schemas/layouts#grid-system), so you may pass breakpoints such as `[(Breakpoint::Md, 2), (Breakpoint::Xl, 3)]`.

## Adding a label to repeater items based on their content

You may add a label for repeater items using the `item_label()` method. It is worked out for each item, inside it, so `context.get()` reads the item's fields:

```rust
use filament::Context;
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")
        .required(true)
        .live(true)])
    .item_label(|context: Context| async move { Ok(context.get_string("name")) })
```

<DynamicSetting language="rust" methods="item_label()" expressions="browser" />

Long labels are truncated to one line until you call `truncate_item_label(false)`. To hide each item's header with its label and buttons, use `item_headers(false)`.

You may also show a label between items using `label_between_items()`, such as `label_between_items("or")`.

## Numbering repeater items

You can add the repeater item's number next to its label using the `item_numbers()` method:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .item_numbers(true)
```

<DynamicSetting language="rust" methods="item_numbers()" expressions="browser" />

## Simple repeaters with one field

You can use the `simple()` method to create a repeater with a single field, using a minimal design:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("invitations")
    .simple(
        TextInput::new("email")
            .email()
            .required(true),
    )
```

Simple repeaters fill and submit a flat list of values, such as `["dan@example.com", "ryan@example.com"]`. Inside an item, the value keeps the field's name, so `context.get("email")` reads it and a hook sets the items as `json!([{ "email": "dan@example.com" }])`.

`simple()` and `schema()` replace each other. A simple repeater can't use a relationship.

## Accessing parent field values

Inside an item, `context.get()` and `context.set()` are relative to that item. Use `../../` to reach fields beside the repeater, or `/` to start at the form root:

```rust
use filament::Context;
use filament::forms::TextInput;

TextInput::new("name")
    .helper_text(|context: Context| async move {
        let team = context.get_string("../../team_name").unwrap_or_else(|| "Untitled".to_owned());

        Ok(format!("Team: {team}"))
    })
```

Server callbacks see the repeater's value as an object keyed by item key, such as `abc` in `members.abc.name`, and browser expressions see its ordered list of keys.

Item keys identify items in the browser, not records, so never use them for authorization.

Any component inside an item can read the nearest repeater from `Context`. `parent_repeater()` returns the repeater's name, `parent_repeater_state_path()` its state path, and `parent_repeater_item_key()` and `parent_repeater_item_index()` the item that holds the component. Each returns `None` outside a repeater:

```rust
use filament::Context;
use filament::forms::TextInput;

TextInput::new("name")
    .helper_text(|context: Context| async move {
        let index = context.parent_repeater_item_index().unwrap_or_default();

        Ok(format!("Member {}", index + 1))
    })
```

## Table repeaters

You can present repeater items in a table using the `table()` method. Pass one `TableColumn` per component in `schema()`, in the same order, including hidden components:

```rust
use filament::forms::{Repeater, Select, TextInput};
use filament::schemas::TableColumn;

Repeater::new("members")
    .table([
        TableColumn::new("Name")
            .mark_as_required(true),
        TableColumn::new("Role")
            .width("12rem"),
    ])
    .schema((
        TextInput::new("name")
            .required(true),
        Select::new("role")
            .options([
                ("member", "Member"),
                ("administrator", "Administrator"),
                ("owner", "Owner"),
            ]),
    ))
```

<DynamicSetting language="rust" methods="table()" expressions="none" />

`mark_as_required(true)` marks the heading only, so use `required(true)` on the field to validate it. The [column settings](../infolists/repeatable-entry#displaying-items-in-a-table) are shared with repeatable entries. A section occupies one cell, and the repeater's own buttons don't need columns.

`table()` and `simple()` replace each other.

### Compact table repeaters

You can make table repeaters more compact by using the `compact()` method, to fit more data in a smaller space:

```rust
use filament::forms::{Repeater, TextInput};
use filament::schemas::TableColumn;

Repeater::new("members")
    .table([TableColumn::new("Name")])
    .compact(true)
    .schema([TextInput::new("name")])
```

<DynamicSetting language="rust" methods="compact()" expressions="browser" />

## Repeater validation

As well as all rules listed on the [validation](validation) page, there are additional rules that are specific to repeaters.

### Number of items validation

You can validate the minimum and maximum number of items that you can have in a repeater by setting the `min_items()` and `max_items()` methods:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .min_items(2)
    .max_items(5)
```

<DynamicSetting language="rust" methods="min_items() max_items()" expressions="browser" />

The add and clone buttons disappear once the repeater has `max_items()` items.

To change their messages, pass the `min` and `max` keys to `validation_messages()`. `:min` and `:max` give the limit.

### Distinct state validation

You may use the `distinct()` method to validate that a field's state is unique across the repeater's items:

```rust
use filament::forms::{Repeater, Select, TextInput};

Repeater::new("members")
    .schema((
        TextInput::new("email")
            .distinct(),
        Select::new("roles")
            .multiple(true)
            .options([("admin", "Admin"), ("editor", "Editor")])
            .distinct(),
    ))
```

<DynamicSetting language="rust" methods="distinct()" expressions="server" />

How the field's state is compared depends on its type:

- A single value fails when another item has the same value, compared as text, or as numbers when both are numeric. Empty values are skipped.
- A list, such as a multiple select's, fails when it shares any value with another item's list.
- A boolean allows one item to be `true`. It fails with `distinct.only_one_must_be_selected` when several are, or, when the field is required, with `distinct.must_be_selected` when none is.

To change the messages, pass the `distinct`, `distinct.only_one_must_be_selected` and `distinct.must_be_selected` keys to `validation_messages()`.

#### Automatically fixing indistinct state

If you'd like a [select](select) to fix indistinct state automatically, you can use the `fix_indistinct_state()` method:

```rust
use filament::forms::{Repeater, Select};

Repeater::new("members")
    .schema([Select::new("role")
        .options([("owner", "Owner"), ("billing", "Billing contact")])
        .fix_indistinct_state(true)])
```

<DynamicSetting language="rust" methods="fix_indistinct_state()" expressions="none" />

When a user chooses an option in one item, Filament removes it from the same select in the repeater's other items. A single select there loses its value, and a multiple select loses that option. While it holds, this method also enables `distinct()` and `live()` on the select.

#### Disabling options when they are already selected in another item

If you'd like to disable a [select](select)'s options when they are already selected in another item, you can use the `disable_options_when_selected_in_sibling_repeater_items()` method:

```rust
use filament::forms::{Repeater, Select};

Repeater::new("members")
    .schema([Select::new("role")
        .options([("owner", "Owner"), ("billing", "Billing contact")])
        .disable_options_when_selected_in_sibling_repeater_items()])
```

An item's own choices stay enabled. This method also enables `distinct()` and `live()` on the select. To [disable more options](select#disabling-specific-options), chain `disable_option_when()`, and both conditions apply.

## Limiting item processing

Each repeater processes at most 100 items, `DEFAULT_MAX_ITEMS_FOR_PROCESSING`, and the form at most 500 items across all its repeaters, `DEFAULT_FORM_MAX_ITEMS_FOR_PROCESSING`. You may change a repeater's limit using `max_items_for_processing()`, and the form's using the form's method of the same name:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .max_items(5)
    .max_items_for_processing(25)
```

<DynamicSetting language="rust" methods="max_items_for_processing()" expressions="none" />

A request with more items than a limit fails with a `422` response. The closure receives the request but not the form's state, so a browser can't choose its own limit. Each request also holds at most as many values as the app's `SERVER_MAX_INPUT_VARS` allows, 1,000 by default. Use `max_items()` for business rules.

## Editing items without a request

In a fixed form, the browser adds, inserts, clones, deletes and reorders items without a request. These edits follow the same [hook timing](live-updates#running-a-hook-when-a-field-changes) as other non-live changes, so call `live(true)` on the repeater if its `after_state_updated()` hook must run immediately.

Filament falls back to requests for a repeater when an edit depends on the server:

- A closure on `addable()`, `deletable()`, `cloneable()`, `reorderable()`, `item_label()` or `max_items()`, a customized button or an extra item action sends every edit to the server. Use [expressions](../schemas/expressions) to keep these settings in the browser.
- A default closure or `fill_using()` on a field inside the items makes adding request the server, as does a `default_items()` closure on a nested repeater.
- A [custom field](custom-fields) without reusable rendering, a server search, a relationship or `fill_using()` on the repeater makes adding and cloning request the server.

The page sends an example item to the browser even when the repeater is empty, so don't put protected information in item defaults or options.

## Customizing the repeater item actions

This field uses action objects for customization of its buttons. Pass a closure to an action registration method. It receives the [`Action`](../actions/overview), which you can customize, and returns it. To read the form or return another component, pass an async closure that also receives the `Context`. Item actions run inside their item, so `context.get()` reads its fields:

- `add_action()`
- `add_between_action()`
- `clone_action()`
- `collapse_action()`
- `collapse_all_action()`
- `delete_action()`
- `expand_action()`
- `expand_all_action()`
- `move_down_action()`
- `move_up_action()`
- `reorder_action()`

Here is an example of how you might customize an action:

```rust
use filament::actions::Action;
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .collapsible(true)
    .collapse_all_action(|action: Action| action.label("Collapse all members"))
```

Calling a method again replaces its callback, and passing `true` restores the default button. Keep these closures read-only, since they run when the schema resolves, not just on a click.

### Confirming repeater actions with a modal

You can confirm actions with a modal by using `requires_confirmation(true)` on the action. You may pass a [`Modal`](../actions/modals) to change its content:

```rust
use filament::actions::Action;
use filament::schemas::Modal;
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .schema([TextInput::new("name")])
    .delete_action(|action: Action| {
        action.modal(Modal::new()
            .heading("Remove this member?")
            .submit_action_label("Remove member"))
    })
```

Confirming removes the item from the form, and its related record is deleted only when the form is saved. Modal text is sent to the browser with the page, so don't put protected information in it.

The `collapse_action()`, `collapse_all_action()`, `expand_action()` and `expand_all_action()` methods don't support confirmation modals, as their buttons don't make a request. Completing a drag that changes the order runs `reorder_action()`, which does.

### Adding extra item actions to a repeater

You may add new [action buttons](../actions/overview) to the header of each repeater item by passing actions to `extra_item_actions()`:

```rust
use filament::Context;
use filament::actions::Action;
use filament::forms::{Repeater, TextInput};
use filament::schemas::Method;
use serde_json::Value;

Repeater::new("members")
    .schema([TextInput::new("email")
        .email()
        .required(true)])
    .extra_item_actions(vec![
        Action::new("send_invitation")
            .action(Method::write(|context: Context, _: Value| async move {
                let item = context.parent_repeater_item_state().await?;
                let _email = item["email"].as_str();
                // ...

                Ok(())
            })),
    ])
```

Each action runs in its item. `context.parent_repeater_item_state()` validates that item's fields and returns its submitted data. If the item isn't valid, the action stops and the errors show on the item's fields.

To read the item's submitted data without validating it, use `context.parent_repeater_item_state_snapshot()`. To change the item's fields, use `context.get()` and `context.set()`, which are relative to the item.

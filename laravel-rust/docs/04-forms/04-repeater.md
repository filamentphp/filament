---
title: Repeater
---

## Introduction

The repeater holds a list of items which the user can add, delete, duplicate and reorder. Each item has its own fields:

```rust
use filament::forms::{Repeater, Select, TextInput};
use filament::schemas::Component;

Repeater::new("members")
    .columns(2)
    .schema([
        Component::from(TextInput::new("name")
            .required(true)),
        Component::from(Select::new("role")
            .options([("admin", "Admin"), ("editor", "Editor")])),
    ])
```

Use [`columns()` and `gap()`](../schemas/overview#setting-columns) to arrange the fields inside each item, not the list of items. To display a collection without editing it or to [preview the repeater](../infolists/repeatable-entry#previewing-a-repeater), use `RepeatableEntry`.

## Editing items without a request

When the browser has everything it needs to render a new item, it adds, inserts, duplicates, deletes and reorders items without a request. The initial page includes an example item with its browser-visible defaults for each repeater, even if the list starts empty. Nested lists start empty when you add a parent. The [item limits](#limiting-processed-items) still apply.

These edits work like changes to other non-live fields. The repeater's [`after_state_updated()` hook](live-updates#running-a-hook-when-a-field-changes) waits for the next live update, writing method or submission, so it may see several edits together. Set `live(true)` on the repeater itself if each list change needs the server. This doesn't make the fields inside the items live.

Use fixed schemas, limits and defaults with `TextInput`, `Select`, `Section` and [form previews](../infolists/repeatable-entry#previewing-a-repeater). Simple, nested and table repeaters with fixed headers work too. You can use [browser expressions](../schemas/expressions) for settings such as a field's label, select options or an item's delete button.

Filament checks what each edit needs. An unrelated field with a label callback, a disabled input or a server search doesn't prevent local edits. The form's `fill_using()` and `submit_using()` can still load and save the data.

- Adding or inserting needs a reusable item and fixed defaults. A default callback, default expression or `fill_using()` on a scalar field makes these operations request the server for that list. Adding a parent with an empty nested list doesn't need the child fields' defaults.
- Duplicating needs a reusable item but copies the current values. A server search, a [custom field](custom-fields) without reusable rendering, a record identity or `fill_using()` on the repeater prevents the browser from creating rows in that branch. Record-backed rows can't be duplicated.
- Deleting and reordering can reuse existing rows, even when adding requires a request. A callback controlling any item operation, such as `addable()` or `deletable()`, sends every list edit in that branch to the server. Even a move can change which row you may delete. Customized buttons and protected state can also require a request for every edit.

A branch includes the outer repeater and its nested lists. If any item needs the server to render it, the browser won't create or duplicate rows anywhere in that branch. Other repeaters can still use their own templates.

If Filament can't determine the item limits, field paths or affected previews in advance, it uses requests for the whole form. Examples include dynamic child schemas, overlapping paths and previews the browser can't rebuild. Validation and saving still run on the server.

## Choosing each item's fields

Pass a closure to `schema()` to choose fields from the current item's values. Make controlling fields live to show changes immediately:

```rust
use filament::Context;
use filament::forms::{Repeater, Select, TextInput};
use filament::schemas::Component;

Repeater::new("contacts")
    .schema(|context: Context| async move {
        Ok(vec![
            Component::from(Select::new("kind")
                .default("person")
                .options([("person", "Person"), ("company", "Company")])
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

The closure reads state inside the item, including nested items. Use `../../` to read fields beside the repeater, or `/` for the form root. `context.item_key()` and `context.item_index()` return the stable key and current zero-based position while resolving an item's schema. The key follows the item through reordering. These selectors are untrusted, not record identities or authorization checks.

Return a `Schema` to vary the columns or gap by item. A setting on the repeater overrides the matching setting for every item.

A newly appearing field uses its default if it has no value to fill. In a [relationship repeater](persistence#mapping-allowed-attributes), Filament checks the selected record's stored attribute first. Existing fields keep their values. Removed fields leave state, validation and submission. Adding and duplicating resolve the new item's schema. The last `schema()` call replaces the previous configuration. Closures do not run during startup checks, so duplicate keys and overlapping field paths fail the request instead.

> [!WARNING]
> Keep schema callbacks read-only and authorize from the request or server-owned data. Users can select schema branches through browser state.

## Submitting items

The submit handler receives the items as a list, in order:

```rust
use serde::Deserialize;

#[derive(Deserialize)]
struct Member {
    name: String,
    role: Option<String>,
}

#[derive(Deserialize)]
struct Settings {
    #[serde(default)]
    members: Vec<Member>,
}
```

The form's [`fill_using()`](overview#filling-a-form) fills them from a list too.

## Repeating one field

When each item holds just one value, such as an email address to invite, pass that field to the `simple()` method instead of a schema. The repeater shows each field beside its item's buttons where space allows, without the field's label, and its value is a flat list of the field's values:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("invitations")
    .simple(
        TextInput::new("email")
            .email()
            .required(true),
    )
```

The form's `fill_using()` fills it from a list of values, such as `["dan@example.com", "ryan@example.com"]`, and the submit handler receives one, as `Vec<String>`. Each item still has a key, and holds its value under the field's name, so validation errors show at `invitations.<item key>.email`, and callbacks inside an item read it with `context.get("email")`. A hook that sets the items sets them that way too, such as `json!([{ "email": "dan@example.com" }])`. The field may be a repeater with `simple()` too, for a list of lists, or a [custom field](custom-fields).

Calling `simple()` replaces the `schema()` and clears any [table columns](#editing-items-in-a-table). Calling `schema()` replaces `simple()`. A simple repeater can't [edit related records](#editing-related-records), as their items need more than one value.

Nested simple repeaters keep the same unframed layout. Use an ordinary outer repeater if users need visually distinct groups.

## Editing items in a table

Use `table()` to display one row per item. Pass one `TableColumn` per immediate component in schema order, including hidden components and actions you add to `schema()`. The repeater's own buttons don't need columns, even when you customize them. A mismatch fails at startup for fixed schemas and columns, or at render time for callbacks:

```rust
use filament::forms::{Repeater, Select, TextInput};
use filament::schemas::{Component, TableColumn};

Repeater::new("members")
    .table([
        TableColumn::new("Member")
            .mark_as_required(true),
        TableColumn::new("Role")
            .width("12rem"),
    ])
    .schema([
        Component::from(TextInput::new("name")
            .label("Member")
            .required(true)),
        Component::from(Select::new("role")
            .options([("admin", "Admin"), ("editor", "Editor")])),
    ])
```

`mark_as_required(true)` marks the header only. Use `required(true)` on the field for validation. Keep field labels meaningful when the items stack in narrow containers. The [header settings](../infolists/repeatable-entry#displaying-a-table) are shared with read-only tables.

A nonempty `table()` or a `table()` callback replaces `simple()` and keeps its field as the item schema. The form then fills and submits a list of objects, even if the callback returns no columns. Pass `table([])` to clear the table without changing how items are stored.

<DynamicSetting language="rust" methods="table()" expressions="none" />

<DynamicSetting language="rust" methods="mark_as_required()" expressions="server" />

## Setting the add button's label

The button that adds an item is labelled "Add to" and the repeater's label until you set another using the `add_action_label()` method:

```rust
use filament::forms::Repeater;

Repeater::new("members")
    .add_action_label("Add member")
```

<DynamicSetting language="rust" methods="add_action_label()" expressions="browser" />

## Customizing repeater buttons

Each callback receives a fresh [action](../actions/overview) with the repeater operation already configured. For a default [confirmation](../actions/overview#asking-for-confirmation), return `Ok(action.requires_confirmation(true))`. To customize the dialog, pass a `Modal` instead:

```rust
use filament::Heroicon;
use filament::forms::{Repeater, TextInput};
use filament::actions::Modal;

Repeater::new("members")
    .modify_add_action_using(|_, action| async move {
        Ok(action
            .label("Add member")
            .icon(Heroicon::Plus))
    })
    .modify_delete_action_using(|_, action| async move {
        Ok(action
            .icon_button()
            .icon(Heroicon::Trash)
            .modal(Modal::new()
                .heading("Remove this member?")
                .submit_action_label("Remove")))
    })
    .schema([TextInput::new("name")])
```

Use `modify_add_action_using()`, `modify_add_between_action_using()`, `modify_move_up_action_using()`, `modify_move_down_action_using()`, `modify_duplicate_action_using()` or `modify_delete_action_using()`. Keep these callbacks read-only: they run when resolving the schema, not just on a click.

The Add callback runs inside the collection. Use `context.get("../title")` to read a field beside the repeater. The other callbacks run inside the item with its schema's [subject](subjects), where you can read `context.item_key()`, `context.item_index()` and fields such as `context.get("name")`. Use `context.get("../../title")` to reach the same field beside the repeater from an item.

Return the configured action or another component. Replacing the component or its operation replaces the default behavior. Calling the same method again replaces its callback. To remove a customization, import `filament::forms::RepeaterAction` and call `reset_action(RepeaterAction::Delete)`, for example.

The repeater's settings still determine which buttons appear. Default operations recheck their capabilities and limits on the server. A confirmation or action form guards only that invocation, not other ways of editing a draft. Validate and authorize the final collection before saving.

## Preventing changes to the items

The user adds, deletes, duplicates and reorders items until you prevent it using the `addable()`, `deletable()`, `duplicable()` and `reorderable()` methods. The fields inside the items stay editable, so a list whose items come from elsewhere can still have its values changed:

```rust
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .addable(false)
    .deletable(false)
    .duplicable(false)
    .reorderable(false)
    .schema([TextInput::new("name")])
```

<DynamicSetting language="rust" methods="addable() deletable() duplicable() reorderable()" expressions="browser" />

`addable()` and `reorderable()` are worked out for the whole repeater, and `deletable()` and `duplicable()` for each item, inside it, so `context.get()` reads the item's own fields:

```rust
use filament::Context;
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .deletable(|context: Context| async move {
        Ok(context.get_string("role").as_deref() != Some("owner"))
    })
    .schema([
        TextInput::new("name"),
        TextInput::new("role"),
    ])
```

The browser hides buttons for changes these settings don't allow. The server checks the settings again when a request calls a repeater action directly. They don't restrict the list the browser submits. Validate the submitted items and authorize any changes before saving them.

## Inserting items between others

The user adds items at the end of the list. You may also let them add an item between two others using the `add_between()` method, which shows a button between each pair of items:

```rust
use filament::forms::Repeater;

Repeater::new("members")
    .add_between(true)
    .add_between_action_label("Add a member here")
```

The new item gets its fields' defaults, with the same [hook timing](#editing-items-without-a-request) as an item added at the end. The button is labelled "Insert between" until you set another using the `add_between_action_label()` method. Adding between items needs `addable()` too, and stops at the repeater's [item limit](#limiting-processed-items).

<DynamicSetting language="rust" methods="add_between() add_between_action_label()" expressions="browser" />

## Aligning the add button

The add button sits at the start of the line under the items until you move it using the `add_action_alignment()` method:

```rust
use filament::Alignment;
use filament::forms::Repeater;

Repeater::new("members")
    .add_action_alignment(Alignment::Center)
```

It takes `Alignment::Start`, `Alignment::Center` or `Alignment::End`.

<DynamicSetting language="rust" methods="add_action_alignment()" expressions="browser" />

## Limiting processed items

A repeater processes at most 100 items, `DEFAULT_MAX_ITEMS_FOR_PROCESSING`, until you set another limit using the `max_items_for_processing()` method. The user can't add or duplicate items past it, and a request with more fails with a `422`:

```rust
use filament::forms::Repeater;

Repeater::new("members")
    .max_items_for_processing(20)
```

<DynamicSetting language="rust" methods="max_items_for_processing()" expressions="none" />

Its closure works out the limit from the request each time it's needed, without the form's state, since a limit read from the browser's state would let the user raise it.

When repeaters share a state path, the lowest `max_items_for_processing()` limit applies to the shared list. Its items count once toward the form's limit.

Every item's components resolve for each request, so keep the limit as low as the form needs. The fields with items in a form hold at most 500 items together, `DEFAULT_FORM_MAX_ITEMS_FOR_PROCESSING`, so nested repeaters can't multiply. You may change that limit using the form's `max_items_for_processing()` method:

```rust
use filament::forms::Form;

Form::new("settings")
    .max_items_for_processing(1000)
```

Each request also holds at most as many values as the app's `SERVER_MAX_INPUT_VARS` allows a form, 1,000 by default, and each item's key and each of its fields' values counts, so a form whose items hold more values than that in total also needs that setting raised.

A form filled, or set by a hook, with more items than a limit fails the request, naming the field, since that's a mistake in the app.

These limits bound the work a request may cause. They don't validate how many items the user should add, so check a business requirement, such as a minimum item count, with a [validation rule](overview#adding-validation-rules).

## Reading item state

Each item gets a key when the form fills or the user adds the item. It follows the repeater's key and state path, so a `name` field in the item `k3f9` of a `members` repeater has the state path `members.k3f9.name`. Validation errors use these state paths, so each shows under its item's field.

Closures and expressions inside an item read its fields with `context.get()`, and the fields beside the repeater with `../../`, which leaves the item and then the repeater:

```rust
use filament::Context;
use filament::forms::TextInput;

TextInput::new("total")
    .placeholder(|context: Context| async move {
        let quantity = context.get_string("quantity").unwrap_or_default();
        let discount = context.get_string("../../discount").unwrap_or_default();

        Ok(format!("{quantity} less {discount}"))
    })
```

In `context.state()`, a repeater's value is an object keyed by item key, in order. The submit handler receives it as a list.

### Finding the parent repeater

Any component inside an item can read the nearest repeater around it from `Context`. `parent_repeater()` returns the repeater's name, `parent_repeater_state_path()` its absolute state path, and `parent_repeater_item_key()` and `parent_repeater_item_index()` the item that holds the component. Each returns `None` outside a repeater:

```rust
use filament::Context;
use filament::forms::TextInput;

TextInput::new("name")
    .helper_text(|context: Context| async move {
        let index = context.parent_repeater_item_index().unwrap_or_default();
        let path = context.parent_repeater_state_path().unwrap_or_default();
        let count = context
            .get(&format!("/{path}"))
            .as_object()
            .map_or(0, |items| items.len());

        Ok(format!("Member {} of {count}", index + 1))
    })
```

## Editing related records

Use `relationship()` when the repeater edits an [owned collection](persistence#saving-owned-relationships). It enables record identity automatically:

```rust
use filament::forms::{Repeater, TextInput};

use crate::models::{Post, PostNote};

Repeater::new("notes")
    .relationship(Post::notes)
    .schema([TextInput::new(PostNote::body)
        .required(true)])
```

> [!WARNING]
> With persistence enabled, removing an existing item deletes its owned record after authorization. Submitting an empty collection deletes all its existing records. See [saving and deleting related records](persistence#removing-related-records).

For automatic loading and writes, the form must explicitly opt in with `persistence()`. It owns loading, authorization, writes and the transaction. Collection identity preserves each item's `_record` selector through fills, live requests, validation and submission, without rendering an input for it. You may also use `relationship()` with an application-resolved [passive subject](subjects#inheriting-and-overriding-context) for scoped callback context only; it does not fill, save or automatically authorize the root. With manual fill and submit handlers, you may instead enable `record_identity(true)`; your handlers must resolve and authorize those selectors themselves.

Browser item keys remain separate from record IDs. Reordering does not change which record an item selects. New items carry `null`; removing an item requests deletion only when the form submits successfully. `ModelPersistence` resolves existing selectors through the owner's relationship. The form's root write authorization protects all descendant writes; optional child persistence can add checks but cannot bypass that boundary.

`_record` is reserved item metadata in this mode. Do not add a field for it or treat it as trusted. `relationship()` supplies the related model context to descendant callbacks after scoped lookup and any configured child read check. New items have a child model context without a record. `record_identity(true)` alone does not change [subject](subjects).

If a hook switches an item to a different record, replace the whole item. Changing only `_record` leaves the item's other values in form state and can save them to the wrong record.

Disabled or server-hidden fields that opt into submission reload their protected values from the filled item with the same record selector, including nested collections. An existing selector absent from that authorized fill fails with `422`; new items use field defaults. If a hook or submit reload replaces an item's record selector, the browser replaces that item's whole subtree, discarding concurrent edits intended for the previous record.

Record-backed items have no duplicate button, and direct duplicate requests fail with `403`. Related-record copying is not supported.

### Reordering items in a relationship

Without an order column, Filament loads related records by primary key and doesn't save the order of the items. To save it, use the `order_column()` method, passing in an integer column on your related model to store each item's position in:

```rust
use filament::forms::{Repeater, TextInput};

use crate::models::{Comment, Post};

Repeater::new("comments")
    .relationship(Post::comments)
    .schema([TextInput::new(Comment::body)])
    .order_column(Comment::position)
```

`order_column()` also makes the items [reorderable](#preventing-changes-to-the-items). See [saving related row order](persistence#saving-related-row-order) for how positions are written.

## Setting the items from a hook

A [hook](live-updates#running-a-hook-when-a-field-changes) may set the repeater's value to a list of item values, which get keys as a fill's do. An object of item values keeps its keys, in its order:

```rust
use filament::forms::Select;
use serde_json::json;

Select::new("team")
    .options([("core", "Core team")])
    .live(true)
    .after_state_updated(|context| async move {
        context.set("members", json!([{ "name": "Ada Lovelace" }, { "name": "Alan Turing" }]));

        Ok(())
    })
```

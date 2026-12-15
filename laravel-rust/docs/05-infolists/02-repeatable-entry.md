---
title: Repeatable entry
---

## Introduction

Use `RepeatableEntry` to display a read-only [schema](../schemas/overview) for each item in a collection. For example, display each member's name and role from a [JSON subject](overview#reading-structured-data):

```rust
use filament::Schema;
use filament::infolists::{RepeatableEntry, TextEntry};
use serde_json::json;

Schema::new([
    RepeatableEntry::new("team.members")
        .placeholder("No members")
        .schema([
            TextEntry::new("name"),
            TextEntry::new("role"),
        ]),
])
    .subject(json!({"team": {"members": [
        {"name": "Ada", "role": "Team lead"},
        {"name": "Grace", "role": "Member"}
    ]}}))
```

The entry reads a list or keyed object. Each JSON item must be an object or array. The item becomes the subject for its children, so you can nest another `RepeatableEntry` to display a collection inside it. Only the values you choose to display reach the browser, not the entire record. Authorize access before returning data. A visibility expression hides content that's already in the browser.

Use the [forms repeater](../forms/repeater) to edit a collection instead. Display rows don't support fields, forms, actions, action groups, surfaces, persistence mappings or callable component methods.

## Supplying a collection

Use `state()` to override the subject or form preview, even with `Value::Null`. Filament evaluates `default()` only for a missing, null or empty collection. `placeholder()` shows a hint if there are still no items:

```rust
use filament::infolists::{RepeatableEntry, TextEntry};
use serde_json::json;

RepeatableEntry::new("contacts")
    .state(json!({"billing": {"name": "Ada"}}))
    .default(json!([{"name": "Reception"}]))
    .schema([TextEntry::new("name")])
```

<DynamicSetting language="rust" methods="state() default()" expressions="none" />

You can also supply a vector or array of [native records](#displaying-related-records). A `schema()` callback returns a `Schema` or `Vec<Component>` for the current item. Read the item's original object key or list index as a string with `context.item_key()` and its zero-based position with `context.item_index()`. Object keys follow the item if its position changes. Lists use positions as keys.

<DynamicSetting language="rust" methods="schema()" expressions="none" />

By default, more than 100 items fail the request before any row renders. Set `max_items_for_processing(250)` to change the limit for this entry. Each nested collection has its own limit, separate from any form limits. Limit callbacks receive no form state. Limit the underlying query separately to control the volume of data you load.

<DynamicSetting language="rust" methods="max_items_for_processing()" expressions="none" />

## Arranging items in a grid

Use `grid()` to arrange items side by side, and [`columns()` and `gap()`](../schemas/overview#setting-columns) to arrange components **inside** each item. Settings on the entry override the corresponding item schema settings. Each item has a container by default. Use `contained(false)` to remove it:

```rust
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::schemas::{Breakpoint};

RepeatableEntry::new("members")
    .grid([(Breakpoint::Md, 2), (Breakpoint::Xl, 3)])
    .contained(false)
    .columns(2)
    .dense(true)
    .schema([
        TextEntry::new("name"),
        TextEntry::new("role"),
    ])
```

Use `label()`, `hidden_label()` and `inline_label()` on the entry for the whole collection. Child entries inherit the enclosing schema's `inline_label()` setting. [Named slots](overview#adding-content-around-an-entry) on the collection appear once, not inside every row.

<DynamicSetting language="rust" methods="contained() label() hidden_label() inline_label() placeholder()" expressions="browser" />

## Displaying a table

Pass one `TableColumn` per immediate child in schema order, including hidden components. A mismatch fails at startup for fixed schemas and columns, or at render time for callbacks. A table replaces the grid layout. Use `table([])` to return to the list:

```rust
use filament::Alignment;
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::schemas::TableColumn;

RepeatableEntry::new("members")
    .table([
        TableColumn::new("Member")
            .wrap_header(true),
        TableColumn::new("Role")
            .alignment(Alignment::End)
            .width("10rem"),
    ])
    .schema([
        TextEntry::new("name")
            .label("Member"),
        TextEntry::new("role"),
    ])
```

Give each header a nonblank label. Use `hidden_header_label(true)` to hide it visually while keeping its accessible name. In narrow containers, rows stack and show each entry's label or, if it has none, its visible column heading. Header alignment defaults to `Alignment::Start`. Set `width("")` to restore automatic sizing. Use the same `TableColumn` for an [editable table](../forms/repeater#editing-items-in-a-table).

<DynamicSetting language="rust" methods="table()" expressions="none" />

<DynamicSetting language="rust" methods="hidden_header_label() wrap_header() alignment() width()" expressions="server" />

## Previewing a repeater

To show a [form summary](overview#showing-a-form-summary), enable `from_state(true)` on a schema and use the editable repeater's path:

```rust
use filament::Schema;
use filament::forms::{Form, Repeater, TextInput};
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::schemas::{Component, Section};

let preview = Schema::new([
    RepeatableEntry::new("members")
        .placeholder("No members")
        .schema([TextEntry::new("name")
            .placeholder("Unnamed member")]),
])
    .from_state(true);

Form::new("edit")
    .schema([
        Component::from(Repeater::new("members")
            .schema([TextInput::new("name")])),
        Section::new("Directory preview")
            .schema(preview)
            .into(),
    ])
```

The preview follows the repeater's ordered keys, including nested repeaters. Direct text previews follow edits in the browser. When [editing items without a request](../forms/repeater#editing-items-without-a-request), the browser also updates the preview's rows. Use a fixed schema with `TextEntry` and nested `RepeatableEntry` components and a fixed item limit large enough for the source repeater. Overriding the collection's `state()` or supplying fallback rows with `default()` keeps list edits on the server.

Only declared fields available to the browser supply preview values. The preview doesn't bind submitted rows as subjects or add fields to the submission. Treat form state and item keys as untrusted, never as permission to load a record.

## Displaying related records

For Laravel models, query a relationship explicitly. For example, pass `comments()` a [post subject](../forms/subjects#resolving-and-authorizing-an-existing-record) whose resolver has authorized access to the post and its comments. If individual comments have separate permissions, scope the query accordingly:

```rust
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::{Context, Subject};
use laravel::OrAbort;
use serde_json::json;

use crate::models::{Comment, Post};

pub fn comments(post: Subject) -> RepeatableEntry {
    RepeatableEntry::new("comments")
        .subject(post)
        .state(|context: Context| async move {
            let post = context.subject::<Post>()?.or_abort(404)?;

            post.comments()
                .get()
                .await
        })
        .schema([
            TextEntry::new("body")
                .state(|context: Context| async move {
                    let comment = context.subject::<Comment>()?.or_abort(404)?;

                    Ok(json!(comment.body))
                }),
        ])
}
```

Child callbacks can also read the post with `context.parent_subject::<Post>()?`. Filament doesn't serialize models or infer attributes by name. Use the same approach with your own structs, which don't need to implement `Serialize` or `Clone`.

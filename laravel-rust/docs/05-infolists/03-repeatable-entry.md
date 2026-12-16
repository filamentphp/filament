---
title: Repeatable entry
---

## Introduction

`RepeatableEntry` displays a [schema](../schemas/overview) for each item in a JSON list, keyed object or vector of records:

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
    .subject(json!({ "team": { "members": [
        { "name": "Ada", "role": "Team lead" },
        { "name": "Grace", "role": "Member" }
    ] } }))
```

The entry reads `team.members` from the nearest [subject](../forms/subjects), and each item becomes the subject for its children, which may include another `RepeatableEntry`. Each JSON item must be an object or list. Filament sends only the display values to the browser, so authorize access before returning the data, and don't rely on an expression in `hidden()` to withhold them.

Items are read-only, so they may contain entries, sections, text and custom display components, but not actions, action groups, surfaces, forms, fields, persistence mappings or component methods. To edit a collection, use a [repeater](../forms/repeater).

## Arranging items in a grid

`grid()` arranges the items, and `columns()` and `gap()` arrange the components **inside** each item, with the usual [responsive breakpoints](../schemas/layouts#grid-system). To remove each item's styled container, use `contained(false)`:

```rust
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::schemas::Breakpoint;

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

<DynamicSetting language="rust" methods="grid()" expressions="none" />

The collection's callbacks, such as `grid()`, `table()` and `label()`, read the items from `context.entry_state()`: a list, or an object for keyed items, with `null` for native records.

`label()`, `hidden_label()` and `inline_label()` set the collection's [label](overview#presenting-the-value), and the item schema inherits the surrounding `inline_label()`. [Named slots](overview#adding-extra-content-to-an-entry) on the collection appear once, not once per item, and fields in them still belong to the surrounding form.

<DynamicSetting language="rust" methods="label() hidden_label() inline_label() placeholder() contained()" expressions="browser" />

## Displaying items in a table

To display items in a table, pass `table()` one `TableColumn` for each direct component in the item schema, in the same order. In narrow containers, rows stack and show each entry's label, or its heading if it has none, so keep meaningful entry labels:

```rust
use filament::Alignment;
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::schemas::TableColumn;

RepeatableEntry::new("members")
    .table([
        TableColumn::new("Member"),
        TableColumn::new("Team role")
            .wrap_header(true)
            .alignment(Alignment::End)
            .width("12rem"),
    ])
    .schema([
        TextEntry::new("name")
            .label("Member"),
        TextEntry::new("role")
            .label("Team role"),
    ])
```

`hidden_header_label(true)` hides a heading visually but keeps it for screen readers, and `wrap_header(true)` lets it wrap. `alignment()` takes `Alignment::Start` (the default), `Alignment::Center` or `Alignment::End`, and `width()` takes a CSS width, or `""` to clear it.

A heading's label may come from a server callback. `mark_as_required(true)` adds a required indicator to the heading, such as to match an [editable table](../forms/repeater#table-repeaters), but doesn't validate the value.

<DynamicSetting language="rust" methods="table()" expressions="none" />

<DynamicSetting language="rust" methods="hidden_header_label() wrap_header() alignment() width() mark_as_required()" expressions="server" />

Hidden components still occupy a cell. A different number of headings and components fails, at startup for fixed declarations or when rendering for callbacks. Pass `[]` to `table()` to return to the list layout.

## Reading a relationship

Query the relationship in a `state()` callback. Here `comments()` receives a [post subject](../forms/subjects#resolving-and-authorizing-an-existing-record) whose resolver has authorized access to the post and its comments:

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
                })
                .tooltip(|context: Context| async move {
                    let post = context.parent_subject::<Post>()?.or_abort(404)?;

                    Ok(format!("On {}", post.title))
                }),
        ])
}
```

Each item's subject is the comment, and `context.parent_subject()` is the post. Filament doesn't read model attributes by name, so read each value in a `state()` callback, and restrict the query to records the user may see. Your own structs work the same way, without `Serialize` or `Clone`.

## Supplying items and choosing their components

`state()` overrides the lookup with a JSON list or keyed object, a vector or array of records, or a server callback returning one. Object keys keep each item's identity when items are reordered, while list indices identify positions:

```rust
use filament::Context;
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::schemas::Component;
use serde_json::{Value, json};

RepeatableEntry::new("contacts")
    .state(json!({
        "billing": { "name": "Ada", "email": "ada@example.com" },
        "support": { "name": "Grace" }
    }))
    .schema(|context: Context| async move {
        let index = context.item_index().unwrap_or_default();
        let has_email = context
            .subject::<Value>()?
            .is_some_and(|contact| contact.get("email").is_some());

        let mut components = vec![Component::from(TextEntry::new("name")
            .label(format!("Contact {}", index + 1)))];
        if has_email {
            components.push(TextEntry::new("email").into());
        }

        Ok(components)
    })
```

The `schema()` callback runs once per item and may return an array, a vector, a tuple or a `Schema`. `context.item_key()` returns the item's key as a string and `context.item_index()` its zero-based position.

`default()` supplies items when the source is missing or empty, and `placeholder()` displays text when there are still none. Even `state(Value::Null)` skips the lookup.

<DynamicSetting language="rust" methods="state() default() schema()" expressions="none" />

## Previewing a repeater

To follow the rows of a repeater in the same form, use `from_state(true)` on the preview schema:

```rust
use filament::Schema;
use filament::forms::{Form, Repeater, TextInput};
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::schemas::Section;

let preview = Schema::new([
    RepeatableEntry::new("members")
        .placeholder("No members")
        .schema([TextEntry::new("name")]),
])
    .from_state(true);

Form::new("directory")
    .schema((
        Repeater::new("members")
            .schema([TextInput::new("name")]),
        Section::new("Preview")
            .schema(preview),
    ))
```

The preview follows the repeater's items, including nested repeaters, and adds nothing to the submission. When you [edit items without a request](../forms/repeater#editing-items-without-a-request), the browser updates the preview too, if the preview schema is fixed and its item limit covers the repeater. [Text previews](overview#showing-entries-alongside-fields) inside it follow declared fields sent to the browser, without `live()`.

Form input doesn't become an item subject, so use the item key only as a selector, never as proof of access. A child schema with `from_state(false)` reads the inherited subject at the surrounding layout's path.

## Limiting processed items

Each repeatable entry accepts up to 100 items. `max_items_for_processing(200)` raises the limit, and a callback runs without form state.

<DynamicSetting language="rust" methods="max_items_for_processing()" expressions="none" />

Exceeding the limit fails the request before any item is built, without truncating the collection or limiting the query. Nested entries have their own limits, and display rows don't count toward a form's limit.

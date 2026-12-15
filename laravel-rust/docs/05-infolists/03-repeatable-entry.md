---
title: Repeatable entry
---

## Introduction

Use `RepeatableEntry` to display a [schema](../schemas/overview) for each item in a JSON list, keyed object or vector of records. For example, display each team member's name and role:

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

The entry reads `team.members` from the nearest [subject](../forms/subjects). Each item becomes the subject for its children, and each JSON item must be an object or list. You can nest another `RepeatableEntry` to display a collection on that item. Filament sends the selected display values, not the source records. Authorize access before returning the data. An expression passed to `hidden()` does not withhold it from the browser.

Items are read-only. Use entries, sections, text or custom display components. Items can't contain actions, action groups, surfaces, forms, fields, persistence mappings or component methods. Use a [repeater](../forms/repeater) to edit a collection instead.

## Arranging items in a grid

Use `grid()` to arrange the items and `columns()` and `gap()` to arrange the components **inside** each item. Both column settings accept the usual [responsive breakpoints](../schemas/overview#setting-columns). Each item has a styled container by default. Use `contained(false)` to remove it:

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

The collection's presentation callbacks, including `grid()`, `table()` and `label()`, read the resolved items from `context.entry_state()`: a list, or an object for keyed items, holding each JSON item, with `null` for native records.

Use `label()`, `hidden_label()` and `inline_label()` for the collection's [label](overview#presenting-the-value). The item schema inherits the surrounding schema's `inline_label()` setting. [Named slots](overview#adding-extra-content-to-an-entry) on the collection appear once, not once per item. Fields in those outer slots still belong to the surrounding form.

<DynamicSetting language="rust" methods="label() hidden_label() inline_label() placeholder() contained()" expressions="browser" />

## Displaying items in a table

Pass one `TableColumn` for each direct component in the item schema, in the same order. Keep meaningful entry labels. In narrow containers, rows stack and show each entry's label or, if it has none, its visible column heading.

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

Use `hidden_header_label(true)` to hide a heading visually while keeping its accessible name. `wrap_header(true)` lets longer headings wrap. `alignment()` accepts `Alignment::Start` (the default), `Alignment::Center` or `Alignment::End`. Pass a CSS width to `width()` or `""` to clear it. The label in `TableColumn::new()` can also come from a server callback. `mark_as_required(true)` adds a required indicator to the heading, for example to match an [editable table](../forms/repeater#editing-items-in-a-table). It does not validate the value.

<DynamicSetting language="rust" methods="table()" expressions="none" />

<DynamicSetting language="rust" methods="hidden_header_label() wrap_header() alignment() width() mark_as_required()" expressions="server" />

Hidden components still occupy a cell. A different number of headings and components fails. Filament checks fixed declarations at startup. If a callback builds the headings or the item schema, Filament checks when rendering. Pass `[]` to `table()` to return to the list layout.

## Reading a relationship

Query the relationship explicitly in a `state()` callback. For example, pass `comments()` a [post subject](../forms/subjects#resolving-and-authorizing-an-existing-record) whose resolver has authorized access to the post and its comments:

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

The item subject is the comment and `context.parent_subject()` is the post. Filament doesn't serialize models or read their attributes by name, so read each value in a `state()` callback. Restrict the query to records the user may see. The same works for your own structs, which don't need to implement `Serialize` or `Clone`.

## Supplying items and choosing their components

Use `state()` to override the lookup. It accepts a JSON list or keyed object, a vector or array of records, or a server callback returning one of these. Object keys keep the same item identity across reordering; list indices identify positions instead.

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

The `schema()` callback runs once per displayed item and can return a `Vec<Component>` or a `Schema`. `context.item_key()` returns the original key as a string. `context.item_index()` returns its zero-based position.

Use `default()` to supply items when the source is missing, `null` or empty. Even `state(Value::Null)` skips the lookup. `placeholder()` supplies a hint if there are still no items.

<DynamicSetting language="rust" methods="state() default() schema()" expressions="none" />

## Previewing a repeater

Use `from_state(true)` on the preview schema to follow the rows of a repeater in the same form:

```rust
use filament::Schema;
use filament::forms::{Form, Repeater, TextInput};
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::schemas::{Component, Section};

let preview = Schema::new([
    RepeatableEntry::new("members")
        .placeholder("No members")
        .schema([TextEntry::new("name")]),
])
    .from_state(true);

Form::new("directory")
    .schema([
        Component::from(Repeater::new("members")
            .schema([TextInput::new("name")])),
        Section::new("Preview")
            .schema(preview)
            .into(),
    ])
```

The preview follows the repeater's item keys, including nested repeaters. When you [edit items without a request](../forms/repeater#editing-items-without-a-request), the browser updates the preview rows too. Keep the preview schema fixed and its item limit high enough for the repeater. Otherwise, changing the rows refreshes the preview on the server. Direct [text previews](overview#showing-entries-alongside-fields) follow edits in the browser without `live()`. Only declared fields sent to the browser provide preview values. The preview adds nothing to the submission.

Form input does not become an item subject. A child schema with `from_state(false)` reads the inherited subject at the surrounding layout's path. Use the item key only as a selector, never as proof of access. Explicit `state()` or fallback items come from your application instead of the repeater.

## Limiting processed items

Each repeatable entry accepts up to 100 items by default. Use `max_items_for_processing(200)` to raise the limit. A callback runs without form state.

<DynamicSetting language="rust" methods="max_items_for_processing()" expressions="none" />

Exceeding the limit fails the request before Filament builds any item schemas. It does not truncate the collection or limit the source query. Nested entries have independent limits. Display rows do not count toward a form's processing limit.

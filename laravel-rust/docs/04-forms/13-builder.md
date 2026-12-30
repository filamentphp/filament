---
title: Builder
---

## Introduction

The builder lets users combine different types of blocks in any order. For example, an article might have a heading, several paragraphs and an image. If every item has the same fields, use a [repeater](repeater) instead.

Give each block a unique name and its own `schema()`:

```rust
use filament::forms::{Builder, TextInput, Textarea};
use filament::forms::builder::Block;

Builder::new("body")
    .blocks([
        Block::new("heading")
            .schema([TextInput::new("text")
                .required(true)]),
        Block::new("paragraph")
            .schema([Textarea::new("text")
                .required(true)]),
    ])
```

<DynamicSetting language="rust" methods="blocks() schema()" expressions="none" />

The builder starts empty. It fills and submits an ordered list of blocks, each with a `type` and the `data` from that block's fields:

```json
[
    { "type": "heading", "data": { "text": "Opening hours" } },
    { "type": "paragraph", "data": { "text": "Open every day from 9 to 5." } }
]
```

You can store the list in a JSON column. When you display the content, escape text and sanitize any HTML you render.

## Laying out a block's fields

Use [`columns()`, `gap()` and `dense()`](../schemas/layouts#grid-system) on a block to arrange its fields, including in the preview editor. Layout callbacks read the block's fields directly, so `context.get("title")` reads the current block's title.

<DynamicSetting language="rust" methods="columns()" expressions="browser" />

<DynamicSetting language="rust" methods="gap() dense()" expressions="none" />

## Setting a block's label and icon

Filament generates each label from the block name. Use `label()` and `icon()` to customize the picker, and `block_icons(true)` to show the icons in block headers too:

```rust
use filament::Heroicon;
use filament::forms::{Builder, TextInput};
use filament::forms::builder::Block;

Builder::new("body")
    .blocks([
        Block::new("heading")
            .label("Section heading")
            .icon(Heroicon::OutlinedH1)
            .schema([TextInput::new("text")]),
    ])
    .block_icons(true)
```

Use `hidden_label(true)` on a block to hide its header label without hiding its label in the picker. Use `translate_label(true)` to look up the label in the current language.

<DynamicSetting language="rust" methods="label() hidden_label() translate_label() icon() block_icons()" expressions="server" />

### Labelling builder items based on their content

The label closure can read the block's fields using `context.get()`. Make the field [live](live-updates) to update the label as the user types:

```rust
use filament::Context;
use filament::forms::builder::Block;
use filament::forms::TextInput;

Block::new("heading")
    .schema([TextInput::new("text")
        .live(true)])
    .label(|context: Context| async move {
        Ok(match context.item_key() {
            Some(_) => context.get_string("text").unwrap_or_default(),
            None => "Heading".to_owned(),
        })
    })
```

`context.item_key()` and `context.item_index()` return the block's stable key and zero-based position. Both return `None` in the picker.

### Numbering builder items

Filament numbers items in order. Use `block_numbers(false)` to hide the numbers, `truncate_block_label(false)` to let labels wrap, `block_labels(false)` to hide the labels or `block_headers(false)` to hide the entire header, including its actions.

<DynamicSetting language="rust" methods="block_numbers() truncate_block_label() block_labels() block_headers()" expressions="browser" />

## Previewing blocks

Use `block_previews(true)` to add and edit blocks in a modal. Pass the name of a [registered React preview](../../../ui/docs/04-custom-fields.md#previewing-builder-blocks) to `preview()`. Blocks without a preview show their fields inline. Use `without_preview()` to remove a block's preview.

If a block needs [file uploads](file-upload), leave `block_previews()` off. Users can only upload files inline.

```rust
use filament::forms::{Builder, TextInput};
use filament::forms::builder::Block;

Builder::new("body")
    .blocks([
        Block::new("heading")
            .schema([TextInput::new("text")])
            .preview("heading"),
    ])
    .block_previews(true)
```

<DynamicSetting language="rust" methods="preview()" expressions="none" />
<DynamicSetting language="rust" methods="block_previews()" expressions="server" />

### Interacting with block previews

Clicking a preview opens its editor. Chain `block_previews_are_interactive(true)` after `block_previews(true)` to let users interact with links and buttons in a preview and open the editor with the Edit button instead. Calling `block_previews()` again resets interactivity.

<DynamicSetting language="rust" methods="block_previews_are_interactive()" expressions="browser" />

## Adding and deleting items

Users can add blocks at the end or between two items. Customize the buttons with `add_action_label()`, `add_between_action_label()` and `add_action_alignment()`.

Use `addable(false)`, `add_between(false)` or `deletable(false)` to disable the corresponding actions. `label_between_items()` shows text where the insert button is unavailable, for example after `add_between(false)`.

These settings and `reorderable()` control the built-in actions. If your application restricts changes to the submitted list, compare it with the original and authorize those changes before saving.

<DynamicSetting language="rust" methods="add_action_label() add_between_action_label() add_action_alignment() label_between_items() addable() add_between() deletable()" expressions="browser" />

## Reordering items

Drag a block by its handle or focus the handle, press Space, use the arrow keys and press Space again to drop it. Press Escape to cancel. You may also enable move buttons:

```rust
use filament::forms::Builder;

Builder::new("body")
    .blocks([
        // ...
    ])
    .reorderable_with_buttons(true)
    .reorderable_with_drag_and_drop(false)
```

Use `reorderable(false)` to disable reordering. When users reorder blocks, hidden blocks follow the visible ones in their original relative order.

<DynamicSetting language="rust" methods="reorderable() reorderable_with_buttons() reorderable_with_drag_and_drop()" expressions="browser" />

## Collapsing and cloning items

Use `collapsible(true)` to let users collapse individual blocks or all blocks together. Use `collapsed(true)` to start with them collapsed. Enable `cloneable(true)` to let users duplicate a block with its current values.

<DynamicSetting language="rust" methods="collapsible() collapsed() cloneable()" expressions="browser" />

## Customizing the block picker

### Grouping blocks

Use `Block::group()` to group blocks under a label. Apply settings to each block, not to the group. Ungrouped blocks appear first:

```rust
use filament::forms::{Builder, TextInput, Textarea};
use filament::forms::builder::Block;
use filament::schemas::Breakpoint;

Builder::new("body")
    .blocks([
        Block::group("Text", [
            Block::new("heading")
                .schema([TextInput::new("text")]),
            Block::new("paragraph")
                .schema([Textarea::new("text")]),
        ]),
        Block::group("Media", [
            Block::new("image")
                .schema([TextInput::new("url")]),
        ]),
    ])
    .block_picker_columns([(Breakpoint::Md, 2)])
```

### Changing the number of columns and width

The picker uses one column by default. `block_picker_columns(2)` switches to two columns at the `lg` breakpoint. Pass an array to choose breakpoints as shown above. The picker sets its width from the largest column count unless you specify a `block_picker_width()`, such as `Width::TwoExtraLarge` from `filament::Width`.

<DynamicSetting language="rust" methods="block_picker_columns()" expressions="none" />
<DynamicSetting language="rust" methods="block_picker_width()" expressions="browser" />

### Searching blocks

Use `searchable(true)` to filter the available blocks by label as the user types:

```rust
use filament::forms::Builder;

Builder::new("body")
    .blocks([
        // ...
    ])
    .searchable(true)
    .search_prompt("Find a block")
    .no_search_results_message("No matching blocks.")
```

<DynamicSetting language="rust" methods="searchable() search_prompt() no_search_results_message()" expressions="browser" />

## Controlling block visibility and access

`hidden()` and `visible()` control which blocks the user sees. Hiding a block keeps existing items in the form. To restrict who can use a block, use `authorize()` with a boolean, an `Access` decision or a closure returning a decision:

```rust
use crate::models::User;
use filament::Context;
use filament::forms::builder::Block;
use filament::forms::TextInput;
use laravel::auth::Access;

Block::new("promotion")
    .authorize(|context: Context| async move {
        let user = context.request().user::<User>().await?;
        Ok(Access::from(user.is_some_and(|user| user.editor)))
    })
    .schema([TextInput::new("headline")])
```

Filament omits denied types from the picker and checks access again when loading or submitting their data. Only include blocks the current user may access when filling the form.

<DynamicSetting language="rust" methods="hidden() visible()" expressions="server" />
<DynamicSetting language="rust" methods="authorize()" expressions="none" />

## Limiting the number of items

Set `max_items()` on a block to limit that type. Set `min_items()` and `max_items()` on the builder to validate the total:

```rust
use filament::forms::{Builder, TextInput, Textarea};
use filament::forms::builder::Block;

Builder::new("body")
    .blocks([
        Block::new("heading")
            .schema([TextInput::new("text")])
            .max_items(1),
        Block::new("paragraph")
            .schema([Textarea::new("text")]),
    ])
    .min_items(1)
    .max_items(10)
```

Use `without_min_items()` or `without_max_items()` to remove a limit. The [processing limits](repeater#limiting-item-processing) apply separately, even when validation is disabled.

On the builder, both limits can follow changes in the browser:

<DynamicSetting language="rust" methods="min_items() max_items()" expressions="browser" />

On a block, Filament evaluates the limit on the server:

<DynamicSetting language="rust" methods="max_items()" expressions="server" />

## Accessing parent field values

Inside a block's fields, `context.get("text")` reads a sibling in the same block. For `body.first.data.text`, `context.get("../../../language")` reads `language` beside `body`. Use `context.get("/language")` to start from the form root.

The `blocks()` closure runs beside the builder. The `schema()` closure runs inside the block's `data`. In `deletable()` and `cloneable()` closures, use `context.get("type")` and `context.get("data.text")` to read the current item.

The preview editor has its own form. Filament chooses its schema from the original block data, or empty data for a new block. Use field visibility to respond to edits inside the modal. Inside its fields, use `context.ancestor_drafts().last()` to read the parent form's unvalidated draft.

## Lazy loading block schemas

Pass a [lazy schema](../schemas/overview#lazy-loading-a-child-schema) to `schema()` to defer rendering the block's fields until the item is visible. Filament still fills and validates the fields:

```rust
use filament::Schema;
use filament::forms::builder::Block;
use filament::forms::Textarea;

Block::new("paragraph")
    .schema(Schema::new([Textarea::new("text")])
        .lazy_loaded(true))
```

## Customizing the builder item actions

Customize the [item actions](repeater#customizing-the-repeater-item-actions) as you would on a repeater. Use `edit_action()` for the preview editor. For example, to ask before deleting a block:

```rust
use filament::actions::Action;
use filament::forms::Builder;

Builder::new("body")
    .blocks([
        // ...
    ])
    .delete_action(|action: Action| action.requires_confirmation(true))
```

Each `extra_item_actions()` call adds [extra item actions](repeater#adding-extra-item-actions-to-a-repeater). A later action with the same name replaces the earlier one.

In the closure or an action, `context.get("type")` reads the block type and `context.get("data.text")` reads a field. Inside an action, `context.parent_repeater_item_state().await?` validates and returns the block's submitted fields. Use `context.parent_repeater_item_state_snapshot().await?` to read them without validation.

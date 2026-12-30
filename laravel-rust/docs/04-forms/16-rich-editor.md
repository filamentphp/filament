---
title: Rich editor
---

## Introduction

The rich editor lets users format text, add headings, create lists and insert links. It submits HTML by default and `null` when empty:

```rust
use filament::forms::RichEditor;

RichEditor::new("body")
    .placeholder("Write your post…")
```

<DynamicSetting language="rust" methods="placeholder()" expressions="browser" />

## Storing content as JSON

Use `json(true)` to submit a [TipTap](https://tiptap.dev) document instead of HTML. Decode the submission into `Option<serde_json::Value>` instead of `Option<String>`:

```rust
use filament::forms::RichEditor;

RichEditor::new("body")
    .json(true)
```

<DynamicSetting language="rust" methods="json()" expressions="server" />

## Filling the editor

You may fill the editor with HTML or a [TipTap](https://tiptap.dev) document. Limit the size of imported HTML and check that the editor supports its formatting: deep nesting or unclosed formatting tags can exhaust memory or leave the field empty.

Saving removes unsupported nodes and content nested more than 100 levels deep.

Two rich editors with different keys may [share a state path](../schemas/overview#sharing-a-state-path-between-fields). Give plain and rich text fields separate paths, even when a live field switches between them.

## Customizing the toolbar buttons

Use `toolbar_buttons()` to choose the buttons and their order. Each nested array groups related buttons. These are the defaults:

```rust
use filament::forms::RichEditor;

RichEditor::new("body")
    .toolbar_buttons(vec![
        ["bold", "italic", "underline", "strike", "subscript", "superscript", "link"].into(),
        ["h2", "h3"].into(),
        ["alignStart", "alignCenter", "alignEnd"].into(),
        ["blockquote", "codeBlock", "bulletList", "orderedList"].into(),
        ["table"].into(),
        ["undo", "redo"].into(),
    ])
```

You may also use `paragraph`, `h1`, `h4`, `h5`, `h6`, `alignJustify`, `code`, `highlight`, `small`, `lead`, `textColor`, `horizontalRule`, `details`, `grid` and `clearFormatting`.

An [image policy](#attaching-images) adds `attachFiles` next to `table` on the default toolbar. Users can edit existing images. To allow new uploads and replacements, configure `save_uploaded_file_attachment_using()` too.

Registering [custom blocks](#using-custom-blocks) or [merge tags](#using-merge-tags) adds `customBlocks` or `mergeTags` to the same group.

Grids support up to 12 columns; tables support up to 100 columns and 10,000 cells after expanding row and column spans. Importing a larger grid or table keeps its text as a plain paragraph instead of preserving the layout.

To change only a few buttons, use `enable_toolbar_buttons()` and `disable_toolbar_buttons()`. Filament applies these changes in order, after resolving the toolbar and any plugin changes:

```rust
use filament::Context;
use filament::forms::RichEditor;

RichEditor::new("body")
    .toolbar_buttons(|context: Context| async move {
        let mut buttons = vec!["bold".into(), "italic".into()];
        if context.get("is_summary") != true {
            buttons.push("table".into());
        }
        Ok(buttons)
    })
    .disable_toolbar_buttons(["italic"])
    .enable_toolbar_buttons(["link"])
```

`disable_all_toolbar_buttons(true)` clears the toolbar. Calling `without_toolbar_buttons()` restores the default layout and clears earlier changes. Hiding a button doesn't restrict pasted content or keyboard shortcuts.

<DynamicSetting language="rust" methods="toolbar_buttons() enable_toolbar_buttons() disable_toolbar_buttons() disable_all_toolbar_buttons()" expressions="none" />

### Using the toolbar with a keyboard

Use Ctrl+B or Command+B to toggle bold. Press Alt+F10 to cycle through the available toolbars, use the arrow keys to move between tools and press Escape to return to the editor.

Opening a dialog preserves the selection or cursor position. When the dialog closes, focus returns to the button or dropdown that opened it on the main toolbar, or to the editor for a floating toolbar.

### Customizing floating toolbars

Use `floating_toolbars()` to pair node names with buttons in keyboard navigation order. By default, only grids and tables have floating toolbars. This example adds a toolbar for selected paragraph text:

```rust
use filament::forms::RichEditor;

RichEditor::new("body")
    .floating_toolbars([
        ("paragraph", vec!["bold", "italic", "link"]),
        ("grid", vec!["gridAddColumnBefore", "gridAddColumnAfter", "gridDeleteColumn", "gridDelete"]),
        ("table", vec![
            "tableAddColumnBefore", "tableAddColumnAfter", "tableDeleteColumn",
            "tableAddRowBefore", "tableAddRowAfter", "tableDeleteRow",
            "tableMergeCells", "tableSplitCell", "tableToggleHeaderRow", "tableToggleHeaderCell", "tableDelete",
        ]),
    ])
```

Pass `Vec::new()` to remove floating toolbars or use `without_floating_toolbars()` to restore the defaults.

<DynamicSetting language="rust" methods="floating_toolbars()" expressions="none" />

### Grouping toolbar buttons into dropdowns

Use `ToolbarButtonGroup` to put several buttons in a dropdown. Use `icon()` to give the dropdown a fixed icon instead of the active tool's icon:

```rust
use filament::forms::{RichEditor, ToolbarButtonGroup};

RichEditor::new("body")
    .toolbar_buttons(vec![
        ToolbarButtonGroup::new("Style")
            .buttons(["paragraph", "h2", "h3"])
            .into(),
        ["bold", "italic", "link"].into(),
    ])
```

<DynamicSetting language="rust" methods="buttons() icon()" expressions="server" />

### Using textual dropdown toolbar buttons

Use `textual_buttons(true)` on a `ToolbarButtonGroup` to show text labels beside the icons in its dropdown:

```rust
use filament::forms::{RichEditor, ToolbarButtonGroup};

RichEditor::new("body")
    .toolbar_buttons(vec![
        ToolbarButtonGroup::new("Style")
            .buttons(["paragraph", "h2", "h3"])
            .textual_buttons(true)
            .into(),
        ["bold", "italic", "link"].into(),
    ])
```

<DynamicSetting language="rust" methods="textual_buttons()" expressions="server" />

## Setting the height

The editor starts at `10rem` and grows with the content. Set a maximum height to scroll longer content inside the editor:

```rust
use filament::forms::RichEditor;

RichEditor::new("body")
    .min_height("12rem")
    .max_height("28rem")
```

<DynamicSetting language="rust" methods="min_height() max_height()" expressions="browser" />

## Keeping the toolbar visible

Use `sticky_toolbar(true)` to keep the toolbar visible while scrolling the page:

```rust
use filament::forms::RichEditor;

RichEditor::new("body")
    .sticky_toolbar(true)
```

<DynamicSetting language="rust" methods="sticky_toolbar()" expressions="browser" />

## Customizing text colors

Enable `textColor` to offer the default palette. Use `text_colors()` to replace it. A `TextColor` can have a separate dark mode color. Add `custom_text_colors(true)` to let users enter a hex color:

```rust
use filament::forms::{RichContent, RichEditor, TextColor};
use filament::infolists::TextEntry;

let content = RichContent::new()
    .text_colors([
        ("brand", TextColor::new("Brand", "#123456")
            .dark_color("#abcdef")),
        ("#0369a1", "Ocean".into()),
    ])
    .custom_text_colors(true);

let editor = RichEditor::new("body")
    .rich_content(&content)
    .enable_toolbar_buttons(["textColor"]);

TextEntry::new("body")
    .rich_content(content)
```

Set `text_colors()` on an individual field or renderer to override the shared palette. Use `without_text_colors()` to inherit it again. Only the field accepts callbacks:

<DynamicSetting language="rust" methods="text_colors()" expressions="none" />
<DynamicSetting language="rust" methods="custom_text_colors()" expressions="server" />

## Attaching images

Use an [upload policy](upload-policies) on `RichContent` to share file access between the editor and the saved post. Images appear inline with text. The editor stores an image ID, alternative text and an optional width. It ignores image URLs in the document.

This example uses a private `local` disk with temporary URLs enabled and an `attachments` table with an auto-incrementing integer ID, `user_id` and `path`:

```rust
use filament::Upload;
use filament::forms::{RichContent, RichEditor};
use filament::infolists::TextEntry;
use laravel::OrAbort;
use laravel::db::{self, col, values};
use laravel::storage;
use laravel::time::ToSpan;

use crate::models::User;

let policy = Upload::new("post-images")
    .disk("local")
    .directory("post-images")
    .accepted_file_types(["image/jpeg", "image/png"])
    .max_size(2048)
    .resolve_existing_using(|context, reference| async move {
        let Ok(id) = reference.parse::<i64>() else {
            return Ok(None);
        };
        if id < 1 || id.to_string() != reference {
            return Ok(None);
        }
        let user = context.request().user::<User>().await?.or_abort(403)?;

        db::table("attachments")
            .filter(col("id").eq(id))
            .filter(col("user_id").eq(user.id))
            .value("path")
            .await
    })
    .preview_url_using(|_, file| async move {
        let url = storage::disk(&file.disk)?
            .temporary_url(&file.path, 5.minutes())
            .await?;

        Ok(Some(url))
    });

let content = RichContent::new()
    .upload(policy);

let editor = RichEditor::new("body")
    .rich_content(&content)
    .save_uploaded_file_attachment_using(|context, reference| async move {
        let user = context.request().user::<User>().await?.or_abort(403)?;
        let path = context.current_upload()?.store(&reference).await?;
        let id = db::table("attachments")
            .insert_get_id(values! { user_id: user.id, path: path }, "id")
            .await?;

        Ok(id.to_string())
    })
    .resizable_images(true);

TextEntry::new("body")
    .rich_content(&content)
```

`resolve_existing_using()` must authorize each ID, including IDs already in a saved document. Return `None` to deny access. Filament checks the file before showing it and rejects a submission that references an inaccessible file.

`TextEntry` supplies the current context. When rendering elsewhere, use `content.renderer(body).to_html_with_context(&context).await?`. Without a context, access or a preview URL, the renderer shows the escaped alternative text.

### Displaying public images

Use `disk("public")` on the policy. In `preview_url_using()`, return a private temporary URL when `file.is_temporary()` is true and a public URL for permanent files.

The example only lets the uploader resolve an ID. For other readers, check that the image belongs to a post they can read. For guests, use `scope_using()` on a separate display policy that isn't bound to an upload field.

### Validating uploaded images

The policy accepts JPEG and PNG files up to 12,288 KB by default. The example lowers the limit to 2,048 KB. You can also allow AVIF, BMP, GIF, ICO and WebP, but not SVG or non-image files.

Filament reads each distinct saved image to check these rules when displaying or submitting it. On a remote disk such as S3, each check downloads the file.

### Uploading and resizing images

Users can choose, paste or drop images. Select an image to replace it or edit its alternative text. Press **F2** on a selected image to open **Edit image**, even without a toolbar button.

With `resizable_images(true)`, users can drag a corner or type a whole number from 1 to 10,000 in the **Width (pixels)** field in **Edit image**. Clear the field to restore the original size. Filament preserves the aspect ratio and doesn't change the original file.

Use `file_attachments(false)` to prevent new uploads and remove `attachFiles` from the default toolbar, or `without_file_attachments()` to follow the toolbar again. On a custom toolbar, include `attachFiles` or use `file_attachments(true)` to allow pasting and dropping without a button.

Modals and slide-overs let users edit existing images but don't accept new uploads. Call `without_save_uploaded_file_attachment_using()` to disable uploads and the replacement picker on a page too.

Users can still submit other attachment IDs that your resolver allows. To prevent substitutions, compare the submitted IDs with those in the saved document.

Use `without_upload()` on the editor to restore the shared policy. On `RichContent`, it removes the policy.

Use `uploading_file_message("Uploading photo…")` to change the progress message or `without_uploading_file_message()` to restore the default.

<DynamicSetting language="rust" methods="file_attachments()" expressions="none" />
<DynamicSetting language="rust" methods="resizable_images() uploading_file_message()" expressions="server" />

### Cleaning up attachments

Filament calls `save_uploaded_file_attachment_using()` once per distinct new image in the field after validation succeeds. Return a permanent ID without the reserved `tmp:` or `stage:` prefix. Existing IDs stay unchanged.

If validation fails, users can retry with the same temporary upload until it expires. [Schedule cleanup](upload-policies#cleaning-up-files) for expired uploads, including abandoned edits. Your application must remove unused permanent files and attachment records if a later save fails or an image is removed from its last post.

## Reading the field before submission

Pass the field's raw state to `RichContentRenderer::new(context.get("body"))`. Use `to_array()` to read the document or `to_text()` to read the text.

For custom frontend fields, see [Reusing the rich editor](../../../ui/docs/04-custom-fields.md#reusing-the-rich-editor) for the field's value format.

## Rendering rich content

Treat stored HTML and JSON as untrusted. `RichContentRenderer` keeps supported formatting, removes unsafe links and escapes text before rendering HTML:

```rust
use filament::forms::RichContent;
use filament::infolists::TextEntry;

let content = RichContent::new();
let body = "<h2>Studio hours</h2><p>Open <strong>Saturday</strong>.</p>";
let renderer = content.renderer(body);

TextEntry::new("body")
    .state(body)
    .rich_content(content)
```

Use [TextEntry](../infolists/text-entry#rendering-html) with `rich_content()` for whole documents, including colors, alignment, grids and tables. For inline formatting with a plain text fallback, use [Text](../schemas/primes) with `Text::new(renderer)`.

Both components support relative, HTTP(S), `mailto:` and `tel:` links allowed by the renderer. `rich_content()` preserves new-tab links. The HTML returned by `to_html()` preserves the renderer's allowed links and new-tab settings.

Use `to_html()` for an HTML string, `to_text()` for plain text or `to_array()` for the document. Use `content()` to replace the HTML or document, or `without_content()` to clear it without changing the renderer's settings.

### Modifying nodes when rendering HTML

Use `process_nodes_using()` to change nodes for HTML output only. For example, you can lower headings by one level without changing the stored document, `to_array()` or `to_text()`:

```rust
use filament::forms::RichContentRenderer;

let html = RichContentRenderer::new("<h2>Studio hours</h2>")
    .process_nodes_using(|node| {
        if node["type"] == "heading" {
            let level = node["attrs"]["level"].as_u64().unwrap_or(1);
            node["attrs"]["level"] = (level + 1).min(6).into();
        }
    })
    .to_html();
```

## Sharing the content settings

Use `RichContent` to give the editor and renderer the same settings. `link_protocols()` restricts links to a subset of `http`, `https`, `mailto` and `tel`. Relative links are always allowed.

```rust
use filament::forms::{RichContent, RichEditor};

let content = RichContent::new()
    .json(true)
    .link_protocols(["https", "mailto"]);

let editor = RichEditor::new("body")
    .rich_content(&content);

let body = r#"<p>Read the <a href="/schedule">schedule</a>.</p>"#;
let html = content.renderer(body).to_html();
```

Use `json(false)` on a field to submit HTML instead, or `without_json()` to inherit the shared setting again. Use `without_rich_content()` to remove the shared settings.

You can also set `link_protocols()` on the field or renderer. Use `without_link_protocols()` to inherit the shared protocols again. Only the field accepts a callback:

<DynamicSetting language="rust" methods="link_protocols()" expressions="none" />

## Using custom blocks

Implement `RichContentCustomBlock` and register the block on your shared content settings. Give each block a stable, non-empty ID unique across all groups. Filament stores the ID and configuration, so changing the preview or rendered HTML doesn't require updating existing documents.

```rust
use filament::Heroicon;
use filament::actions::Action;
use filament::forms::{RichContent, RichContentCustomBlock, RichEditor, TextInput};
use filament::infolists::TextEntry;
use serde_json::{Value, json};

struct HeroBlock;

impl RichContentCustomBlock for HeroBlock {
    fn id(&self) -> &str {
        "hero"
    }

    fn icon(&self) -> Option<String> {
        Heroicon::OutlinedPhoto.into()
    }

    fn configure_editor_action(&self, action: Action) -> Action {
        action.schema([TextInput::new("heading")
            .required(true)
            .max_length(120)])
    }

    fn to_preview_html(&self, config: &Value) -> Option<String> {
        self.to_html(config, &json!({}))
    }

    fn to_html(&self, config: &Value, data: &Value) -> Option<String> {
        let escape_text = |text: &str| text
            .replace('&', "&amp;")
            .replace('<', "&lt;")
            .replace('>', "&gt;");
        let heading = escape_text(config["heading"].as_str().unwrap_or("Welcome"));
        let site = escape_text(data["siteName"].as_str().unwrap_or_default());

        Some(format!(r#"<section class="hero"><h2>{heading}</h2>{site}</section>"#))
    }
}

let content = RichContent::new()
    .custom_blocks([HeroBlock
        .group("Layout")
        .data(|| json!({"siteName": "Workshop Studio"}))]);

let editor = RichEditor::new("body")
    .rich_content(&content);

let entry = TextEntry::new("body")
    .rich_content(&content);

let body = json!({"type": "doc", "content": [
    {"type": "customBlock", "attrs": {"id": "hero", "config": {"heading": "Summer workshops"}}}
]});

let html = content.renderer(body).to_html();
```

> [!CAUTION]
> Filament trusts the application HTML returned by your registered block. Treat `config` as untrusted even after saving. Check types, escape text, validate URLs and authorize any record lookups in both methods. The example's `escape_text` only escapes text between tags, not attribute values.

Use `custom_blocks([HeroBlock])` for a single block. To mix different block types, convert each to `CustomBlock`, for example `custom_blocks([CustomBlock::from(HeroBlock), QuoteBlock.into()])`.

Pass a JSON value or a closure to `data()` to supply additional data to `to_html()`. The editor doesn't receive this data. The closure runs when the renderer encounters the block.

On the field or renderer, `custom_blocks(Vec::<HeroBlock>::new())` disables the shared blocks and `without_custom_blocks()` restores them. Unregistered blocks produce no HTML.

If the field no longer registers a block or the user can't run its action, they can keep, move or remove existing copies. The form rejects new copies and changes to their settings. Use the `custom_block` key in [`validation_messages()`](validation#validation-messages) to change the error message.

In an action dialog, Filament checks existing blocks and mentions against the record, the server fill or a fixed default in a fixed schema. Load authorized content in a `fill_form()` callback instead of the field's `fill_using()` callback.

Filament trusts the values your `fill_form()` callback returns. Don't return browser input. Use [a state expression](../actions/overview#collecting-input-before-running-an-action) to copy a draft value or [`fill_form_from_argument()`](../actions/overview#filling-a-form-from-an-argument) for opening arguments.

Form validation doesn't cover imports or direct API writes. Apply the same restrictions there.

Store large integer IDs in block settings as strings. JavaScript can round integers above `9007199254740991` when the user edits the document.

Only the field accepts a callback for the list of blocks. Return a vector, or `Ok(None::<Vec<HeroBlock>>)` to inherit the shared blocks.

<DynamicSetting language="rust" methods="custom_blocks()" expressions="none" />

### Configuring the block form and preview

When a user selects or drags a block into the editor, the schema in `configure_editor_action()` opens an [action form](../actions/overview#filling-a-form-from-an-argument). Editing the block opens the same form even when its saved settings are empty.

For a block without settings, return `action.requires_confirmation(true)` to ask before inserting it, or omit `configure_editor_action()` to insert it immediately. Neither option shows an edit button. [Embedded actions](custom-fields#providing-default-modals) can't use `validate_parent_form(true)`.

Override `label()` to change the name derived from the ID, or `preview_label()` to give each instance its own label. Return a [registered icon name](../../../ui/docs/10-icons.md) from `icon()`.

Without `to_preview_html()`, the editor shows the label alone. Return `true` from `should_apply_prose_styling_to_preview()` to use the editor's typography inside the preview.

Previews keep the CSS classes on [supported elements](../../../ui/docs/03-custom-components.md#rendering-formatted-content), but show links and expandable sections as non-interactive content.

### Customizing the blocks panel

The **Blocks** button opens a list. If you set your own toolbar buttons, include `customBlocks`. Use `group()` to add a heading as shown above. Ungrouped blocks appear first.

After registering your blocks, you can customize how the editor shows them:

```rust
use filament::forms::RichEditor;

RichEditor::new("body")
    .active_panel("customBlocks")
    .searchable_custom_blocks(true)
    .custom_blocks_grid(true)
    .sticky_panels(true)
    .minimal_custom_block_controls(true)
```

`active_panel("customBlocks")` opens the panel on load. `searchable_custom_blocks(true)` matches block and group labels. `custom_blocks_grid(true)` replaces the list with a grid, and `sticky_panels(true)` keeps the panel in view as you scroll.

`minimal_custom_block_controls(true)` hides the visible header on blocks with previews. Pass `false` to turn off any of these switches or use `without_active_panel()` to start with the panel closed.

<DynamicSetting language="rust" methods="active_panel() searchable_custom_blocks() custom_blocks_grid() sticky_panels() minimal_custom_block_controls()" expressions="browser" />

## Using merge tags

Use `merge_tags()` to offer placeholders. Users can type `{{` to search by name or label, or open **Merge tags** and click or drag a tag into the document.

```rust
use filament::forms::RichEditor;

RichEditor::new("body")
    .merge_tags([("name", "Customer name"), ("today", "Today")])
    .active_panel("mergeTags")
    .no_merge_tag_search_results_message("No matching placeholders.")
```

Pass a list like `["name", "today"]` to use each name as its label. If you customize the toolbar, include `mergeTags` to keep the panel button.

<DynamicSetting language="rust" methods="merge_tags()" expressions="none" />
<DynamicSetting language="rust" methods="no_merge_tag_search_results_message()" expressions="browser" />

### Rendering content with merge tags

Set the replacement values on `RichContent` and use `merge_tag_labels()` for the names users see in the editor. The field saves the tag ID. The renderer evaluates a closure only if the document uses its tag.

```rust
use filament::forms::{MergeTagValue, RichContent, RichEditor};
use laravel::time::Dates;

let content = RichContent::new()
    .merge_tags([
        ("name", MergeTagValue::from("Ada Brooks")),
        ("today", MergeTagValue::from(|| laravel::now().format("%B %d, %Y"))),
    ])
    .merge_tag_labels([("name", "Customer name"), ("today", "Today")]);

let editor = RichEditor::new("body")
    .rich_content(&content);

let html = content
    .renderer(r#"<p>Hello <span data-type="mergeTag" data-id="name"></span></p>"#)
    .to_html();
```

Only register values the reader may see. A stored document can reference any tag by ID, even if you hide it from the picker. Filament escapes text. Use `filament::HtmlString` for trusted application HTML and escape user input in it.

For text alone, use `merge_tags([("name", "Ada Brooks")])`. Use `MergeTagValue::from()` to mix text, HTML and closures in one list.

You may override the replacements with `merge_tags()` on the renderer. `to_array()` includes the replacements, so save the submitted field value instead. An unknown tag renders as empty text.

## Using mentions

Register a `MentionProvider` for each unique trigger. Merge tags reserve `{{` when enabled. `items()` sends the options to the browser so users can filter them as they type:

```rust
use filament::forms::{MentionProvider, RichContent, RichEditor};

let content = RichContent::new()
    .mentions([
        MentionProvider::new("@")
            .items([(1, "Ada Brooks"), (2, "Lin Chen")])
            .extra_attributes([("class", "author")]),
        MentionProvider::new("#")
            .items([("news", "News"), ("events", "Events")]),
    ]);

RichEditor::new("body")
    .rich_content(&content)
```

Use `mentions()` on the editor or renderer to replace the shared providers. Pass `mentions([])` to disable them or `without_mentions()` to inherit them again. For merge tags, use `merge_tags(Vec::<(&str, &str)>::new())` or `without_merge_tags()`.

Only the field accepts callbacks for the lists of providers and tags. Return a vector or `None` to inherit the shared list.

<DynamicSetting language="rust" methods="mentions() items()" expressions="none" />
<DynamicSetting language="rust" methods="extra_attributes()" expressions="server" />

### Searching mentions from the database

For larger lists, return ID and label pairs from `get_search_results_using()` and `get_labels_using()`. Restrict **both queries** to records the current user may see. For example, if members of an organization may mention each other:

```rust
use filament::forms::MentionProvider;
use laravel::OrAbort;

use crate::models::User;

let people = MentionProvider::new("@")
    .get_search_results_using(|context, search| async move {
        let viewer = context.request().user::<User>().await?.or_abort(401)?;
        let users = context.new_query::<User>()?
            .filter(User::organization_id.eq(viewer.organization_id))
            .filter(User::name.contains(&search))
            .order_by(User::name.asc())
            .order_by(User::id.asc())
            .limit(10)
            .get()
            .await?;

        Ok(users.into_iter().map(|user| (user.id, user.name)))
    })
    .get_labels_using(|context, ids| async move {
        let viewer = context.request().user::<User>().await?.or_abort(401)?;
        let ids: Vec<u64> = ids.iter().filter_map(|id| id.parse().ok()).collect();
        let users = context.new_query::<User>()?
            .filter(User::organization_id.eq(viewer.organization_id))
            .filter(User::id.is_in(ids))
            .get()
            .await?;

        Ok(users.into_iter().map(|user| (user.id, user.name)))
    })
    .url(|_, id, _| async move { Ok(format!("/users/{id}")) });
```

Register `people` with `mentions([people])`. Filament requests up to 100 distinct IDs at a time per trigger. You may customize the messages with `search_prompt()`, `searching_message()`, `no_items_message()` and `no_search_results_message()`.

### Rendering content with mentions

Use the same `RichContent` when [displaying the document](#rendering-rich-content). Filament stores the trigger and ID, looks up the current label and calls `url()` only for a resolved mention. The same [link protocols](#sharing-the-content-settings) apply.

`TextEntry::rich_content()` resolves mentions for the request. When using the renderer directly, use `to_html_with_context(&context).await?` or `to_text_with_context(&context).await?`. Without a context, `to_html()` and `to_text()` use only fixed items and don't generate links.

If a mention is no longer available, Filament shows the trigger and ID without a link. Users can keep, move or remove that mention, but they can't add another copy. Use the `mention` key in [`validation_messages()`](validation#validation-messages) to change the error message.

## Validating the content

`required(true)` rejects a document containing only empty paragraphs. Images, tables, grids, details, horizontal rules, custom blocks, merge tags, mentions and plugin nodes count as content even without text.

`min_length()`, `max_length()` and `length()` count the text, including image alternative text, line breaks and mention triggers and IDs. They exclude formatting and merge tag replacements.

```rust
use filament::forms::RichEditor;

RichEditor::new("body")
    .required(true)
    .min_length(10)
    .max_length(5000)
```

<DynamicSetting language="rust" methods="min_length() max_length() length()" expressions="server" />

## Customizing the loading placeholder

Use `loading_placeholder()` to change the message shown while the editor loads, or `without_loading_placeholder()` to restore the default:

```rust
use filament::forms::RichEditor;

RichEditor::new("body")
    .loading_placeholder("Loading the post editor…")
```

<DynamicSetting language="rust" methods="loading_placeholder()" expressions="browser" />

## Generating content for tests

Use the renderer to turn sample HTML into a valid document for a JSON attribute:

```rust
use filament::forms::RichContentRenderer;

let body = RichContentRenderer::new(
    "<h2>Studio hours</h2><p>We open at <strong>8 am</strong> on weekdays.</p><ul><li>Saturday: 10 am</li><li>Sunday: closed</li></ul>",
)
.to_array();
```

In a model factory, generate the settings that the [block form](#using-custom-blocks) accepts. For example, call `post_body(fake)` from your factory's `definition()` to give the `hero` block a short heading:

```rust
use laravel::model::Faker;
use serde_json::{Value, json};

fn post_body(fake: &mut Faker) -> Value {
    json!({"type": "doc", "content": [
        {"type": "customBlock", "attrs": {"id": "hero", "config": {"heading": fake.words(4)}}},
        {"type": "paragraph", "content": [{"type": "text", "text": fake.paragraph()}]}
    ]})
}
```

For a template, use a registered merge tag ID and an ID your mention provider can resolve. For example, with the `name` tag and the `@` provider above:

```rust
use serde_json::json;

let paragraph = json!({"type": "paragraph", "content": [
    {"type": "text", "text": "Hello "},
    {"type": "mergeTag", "attrs": {"id": "name"}},
    {"type": "text", "text": ", please contact "},
    {"type": "mention", "attrs": {"char": "@", "id": "2"}}
]});
```

## Extending the rich editor

Use `tools()` to define a button and `enable_toolbar_buttons()` to show it. [Register the handler](../../../ui/docs/04-custom-fields.md#registering-rich-editor-tools) under the same name in your frontend. Use `toggle(true)` for a button that indicates whether formatting is active:

```rust
use filament::forms::{RichEditor, RichEditorTool};

RichEditor::new("body")
    .tools([
        RichEditorTool::new("title")
            .label("Title")
            .active_key("heading")
            .active_options([("level", 2)])
            .toggle(true),
    ])
    .enable_toolbar_buttons(["title"])
```

Use `disabled_when_not_active(true)` to make a tool available only when its formatting is active. Use `active_styling(false)` to turn off the visual highlight. Set `icon()` and `hidden_label(false)` to show both an icon and a label.

<DynamicSetting language="rust" methods="tools()" expressions="none" />
<DynamicSetting language="rust" methods="label() active_key() active_options() toggle() disabled_when_not_active() active_styling() hidden_label() icon()" expressions="server" />

### Opening a dialog from a tool

Use `action()` to open a [modal](../actions/modals) by name. Return the validated values from `apply_using()` to the registered handler:

```rust
use filament::forms::{Form, RichEditor, RichEditorTool, TextInput};
use filament::schemas::Modal;
use serde_json::Value;

RichEditor::new("body")
    .tools([
        RichEditorTool::new("citation")
            .action("citation"),
    ])
    .enable_toolbar_buttons(["citation"])
    .surface("citation", Modal::new()
        .heading("Citation")
        .schema([
            Form::new("source")
                .schema([
                    TextInput::new("author")
                        .required(true)
                        .max_length(100),
                ]),
        ])
        .apply_using("source", |_, data: Value| async move { Ok(data) }))
```

<DynamicSetting language="rust" methods="action()" expressions="server" />

### Registering a plugin

Use `RichContentPlugin` to share TipTap extensions, tools and dialogs. Register the plugin on `RichContent` so the editor and renderer both recognize the new formatting. This example pairs a Rust mark with a [registered JavaScript extension](../../../ui/docs/04-custom-fields.md#registering-rich-editor-extensions) for keyboard shortcuts:

```rust
use filament::forms::{RichContent, RichContentPlugin, RichEditor, RichEditorTool, TipTapExtension};

#[derive(Debug)]
struct KeyboardPlugin;

impl RichContentPlugin for KeyboardPlugin {
    fn tiptap_rust_extensions(&self) -> Vec<TipTapExtension> {
        vec![TipTapExtension::mark("keyboard", "kbd")]
    }

    fn tiptap_js_extensions(&self) -> Vec<String> {
        vec!["keyboard".to_owned()]
    }

    fn editor_tools(&self) -> Vec<RichEditorTool> {
        vec![
            RichEditorTool::new("keyboard")
                .toggle(true),
        ]
    }
}

let content = RichContent::new()
    .plugins([KeyboardPlugin]);

let editor = RichEditor::new("body")
    .rich_content(&content)
    .enable_toolbar_buttons(["keyboard"]);

let html = content.renderer("<p>Press <kbd>Enter</kbd>.</p>").to_html();
```

`editor_actions()` returns modals keyed by action name. To change the toolbar from a plugin, return the buttons from `enabled_toolbar_buttons()` and `disabled_toolbar_buttons()`.

You may also call `plugins()` on an individual field or renderer to add plugins after the shared ones. Only the field accepts a callback:

<DynamicSetting language="rust" methods="plugins()" expressions="none" />

Declared text attributes may contain punctuation, such as `ABC/123` or `O'Reilly`. Use nonempty values up to 256 UTF-8 bytes without control characters.

Treat document attributes as user input. The default renderer escapes their values. In `render_html_using()`, escape any values you interpolate into HTML and validate link destinations. Never put executable JavaScript or extension URLs in the field settings.

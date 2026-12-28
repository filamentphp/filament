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

You may fill the editor with HTML or a TipTap document. The browser sends only `null` or an object with a single `document` key containing the document as a JSON string. Filament rejects raw HTML in browser requests.

Two rich editors with different keys may [share a state path](../schemas/overview#sharing-a-state-path-between-fields). Give plain and rich text fields separate paths, even when a live field switches between them.

Filament rejects plain text sent to an editor before update hooks run. If the hook itself switches the field type, it can set a TipTap document at the same time.

Before importing external HTML, limit its size and check that the editor supports its formatting. Deep nesting or unclosed formatting tags can exhaust memory or leave the field empty. Saving removes unsupported nodes and content nested more than 100 levels deep.

When reading the field before submission, pass its raw state to `RichContentRenderer::new(context.get("body"))`. Use `to_array()` to read the document or `to_text()` to read the text.

## Using the toolbar with a keyboard

Use Ctrl+B or Command+B to toggle bold. Press Alt+F10 to focus the toolbar, use the arrow keys to move between tools and press Escape to return to the editor. Tab and Shift+Tab move past the toolbar in one step.

## Storing content as JSON

Use `json(true)` to submit a [TipTap](https://tiptap.dev) document instead of HTML. Decode the submission into `Option<serde_json::Value>` instead of `Option<String>`:

```rust
use filament::forms::RichEditor;

RichEditor::new("body")
    .json(true)
```

<DynamicSetting language="rust" methods="json()" expressions="server" />

## Rendering rich content

Treat stored HTML and JSON as untrusted. `RichContentRenderer` keeps supported formatting, removes unsafe links and escapes text before rendering HTML:

```rust
use filament::forms::RichContentRenderer;
use filament::infolists::TextEntry;

let renderer = RichContentRenderer::new("<h2>Studio hours</h2><p>Open <strong>Saturday</strong>.</p>");

TextEntry::new("body")
    .state(renderer.to_html())
    .html(true)
    .prose(true)
```

Use [TextEntry](../infolists/text-entry#rendering-html) for headings, paragraphs and lists. For inline formatting with a plain text fallback, use [Text](../schemas/primes) with `Text::new(renderer)`.

Both components keep only relative and HTTP(S) links and open them in the same tab. The HTML returned by `to_html()` preserves the renderer's allowed links and new-tab settings.

Use `to_html()` for an HTML string, `to_text()` for plain text or `to_array()` for the document. Use `content()` to replace the HTML or document, or `without_content()` to clear it without changing the renderer's settings.

## Sharing the content settings

Use `RichContent` to give the editor and renderer the same settings. `link_protocols()` restricts links to a subset of `http`, `https`, `mailto` and `tel`. Relative links are always allowed.

```rust
use filament::forms::{RichContent, RichEditor};

let content = RichContent::new()
    .json(true)
    .link_protocols(["https", "mailto"]);

let editor = RichEditor::new("body")
    .rich_content(content);

let body = r#"<p>Read the <a href="/schedule">schedule</a>.</p>"#;
let html = content.renderer(body).to_html();
```

Use `json(false)` on a field to submit HTML instead, or `without_json()` to inherit the shared setting again. Use `without_rich_content()` to remove the shared settings.

You can also set `link_protocols()` on the field or renderer. Use `without_link_protocols()` to inherit the shared protocols again. Only the field accepts a callback:

<DynamicSetting language="rust" methods="link_protocols()" expressions="none" />

## Validating the content

`required(true)` rejects empty paragraphs. `min_length()`, `max_length()` and `length()` count the text, including line breaks, without counting formatting or the markup used to encode characters.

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

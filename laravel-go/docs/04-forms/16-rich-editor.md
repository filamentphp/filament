---
title: Rich editor
---

## Introduction

The rich editor lets users format text, add headings, create lists and insert links. It submits HTML by default and `null` when empty, so decode optional HTML into a `*string`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	Placeholder("Write your post…")
```

<DynamicSetting language="go" methods="Placeholder()" expressions="browser" />

You may fill the editor with HTML or a TipTap document. The browser sends only `null` or an object with a single `document` key containing the document as a JSON string. Filament rejects raw HTML in browser requests.

Two rich editors with different keys may [share a state path](../schemas/overview#sharing-a-state-path-between-fields). Give plain and rich text fields separate paths, even when a live field switches between them.

Filament rejects plain text sent to an editor before update hooks run. If the hook itself switches the field type, it can set a TipTap document at the same time.

Before importing external HTML, limit its size and check that the editor supports its formatting. Deep nesting or unclosed formatting tags can exhaust memory or leave the field empty. Saving removes unsupported nodes and content nested more than 100 levels deep.

When reading the field before submission, pass its raw state to `forms.NewRichContentRenderer(ctx.Get("body"))`. Use `ToArray()` to read the document or `ToText()` to read the text.

## Using the toolbar with a keyboard

Use Ctrl+B or Command+B to toggle bold. Press Alt+F10 to focus the toolbar, use the arrow keys to move between tools and press Escape to return to the editor. Tab and Shift+Tab move past the toolbar in one step.

## Storing content as JSON

Use `JSON(true)` to submit a [TipTap](https://tiptap.dev) document instead of HTML. Decode the document into a `map[string]any`, or a `*map[string]any` for an optional field:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	JSON(true)
```

<DynamicSetting language="go" methods="JSON()" expressions="server" />

## Rendering rich content

Treat stored HTML and JSON as untrusted. `RichContentRenderer` keeps supported formatting, removes unsafe links and escapes text before rendering HTML:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

var renderer = forms.NewRichContentRenderer("<h2>Studio hours</h2><p>Open <strong>Saturday</strong>.</p>")

infolists.NewTextEntry("body").
	State(string(renderer.ToHTML())).
	HTML(true).
	Prose(true)
```

Use [TextEntry](../infolists/text-entry#rendering-html) for headings, paragraphs and lists. For inline formatting with a plain text fallback, use [Text](../schemas/primes#rendering-html) with `schemas.NewText(renderer.ToHTML())`.

Both components keep only relative and HTTP(S) links and open them in the same tab. The `filament.HTMLString` returned by `ToHTML()` preserves the renderer's allowed links and new-tab settings.

Use `ToText()` for plain text or `ToArray()` for the document. Use `Content()` to replace the HTML or document, or `WithoutContent()` to clear it without changing the renderer's settings.

## Sharing the content settings

Use `RichContent` to give the editor and renderer the same settings. `LinkProtocols()` restricts links to a subset of `http`, `https`, `mailto` and `tel`. Relative links are always allowed.

```go
import "github.com/filamentphp/filament-laravel-go/forms"

var content = forms.NewRichContent().
	JSON(true).
	LinkProtocols([]string{"https", "mailto"})

forms.NewRichEditor("body").
	RichContent(content)

var body = `<p>Read the <a href="/schedule">schedule</a>.</p>`
var html = content.Renderer(body).ToHTML()
```

Use `JSON(false)` on a field to submit HTML instead, or `WithoutJSON()` to inherit the shared setting again. Use `WithoutRichContent()` to remove the shared settings.

You can also set `LinkProtocols()` on the editor or renderer. Use `WithoutLinkProtocols()` to inherit the shared protocols again. Only the editor accepts a callback:

<DynamicSetting language="go" methods="LinkProtocols()" expressions="none" />

## Validating the content

`Required(true)` rejects empty paragraphs. `MinLength()`, `MaxLength()` and `Length()` count the text, including line breaks, without counting formatting or the markup used to encode characters.

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	Required(true).
	MinLength(10).
	MaxLength(5000)
```

<DynamicSetting language="go" methods="MinLength() MaxLength() Length()" expressions="server" />

## Customizing the loading placeholder

Use `LoadingPlaceholder()` to change the message shown while the editor loads, or `WithoutLoadingPlaceholder()` to restore the default:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	LoadingPlaceholder("Loading the post editor…")
```

<DynamicSetting language="go" methods="LoadingPlaceholder()" expressions="browser" />

## Generating content for tests

Use the renderer to turn sample HTML into a valid document for a JSON attribute:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

var body = forms.NewRichContentRenderer(
	"<h2>Studio hours</h2><p>We open at <strong>8 am</strong> on weekdays.</p><ul><li>Saturday: 10 am</li><li>Sunday: closed</li></ul>",
).ToArray()
```

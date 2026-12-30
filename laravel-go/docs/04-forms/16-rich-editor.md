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

## Storing content as JSON

Use `JSON(true)` to submit a [TipTap](https://tiptap.dev) document instead of HTML. Decode the document into a `map[string]any`, or a `*map[string]any` for an optional field:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	JSON(true)
```

<DynamicSetting language="go" methods="JSON()" expressions="server" />

## Filling the editor

You may fill the editor with HTML or a [TipTap](https://tiptap.dev) document. Limit the size of imported HTML and check that the editor supports its formatting: deep nesting or unclosed formatting tags can exhaust memory or leave the field empty.

Saving removes unsupported nodes and content nested more than 100 levels deep.

Two rich editors with different keys may [share a state path](../schemas/overview#sharing-a-state-path-between-fields). Give plain and rich text fields separate paths, even when a live field switches between them.

## Customizing the toolbar buttons

Use `ToolbarButtons()` to choose the buttons and their order. Each nested slice groups related buttons. These are the defaults:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	ToolbarButtons([][]string{
		{"bold", "italic", "underline", "strike", "subscript", "superscript", "link"},
		{"h2", "h3"},
		{"alignStart", "alignCenter", "alignEnd"},
		{"blockquote", "codeBlock", "bulletList", "orderedList"},
		{"table"},
		{"undo", "redo"},
	})
```

You may also use `paragraph`, `h1`, `h4`, `h5`, `h6`, `alignJustify`, `code`, `highlight`, `small`, `lead`, `textColor`, `horizontalRule`, `details`, `grid` and `clearFormatting`.

An [image policy](#attaching-images) adds `attachFiles` next to `table` on the default toolbar. Users can edit existing images. To allow new uploads and replacements, configure `SaveUploadedFileAttachmentUsing()` too.

Grids support up to 12 columns; tables support up to 100 columns and 10,000 cells after expanding row and column spans. Importing a larger grid or table keeps its text as a plain paragraph instead of preserving the layout.

To change only a few buttons, use `EnableToolbarButtons()` and `DisableToolbarButtons()`. Filament applies these changes in order, after resolving the toolbar and any plugin changes:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRichEditor("body").
	ToolbarButtons(func(ctx *filament.Context) ([]string, error) {
		if ctx.Get("is_summary") == true {
			return []string{"bold", "italic"}, nil
		}

		return []string{"bold", "italic", "table"}, nil
	}).
	DisableToolbarButtons([]string{"italic"}).
	EnableToolbarButtons([]string{"link"})
```

`DisableAllToolbarButtons(true)` clears the toolbar. Calling `WithoutToolbarButtons()` restores the default layout and clears earlier changes. Hiding a formatting button doesn't restrict pasted formatting or keyboard shortcuts.

<DynamicSetting language="go" methods="ToolbarButtons() EnableToolbarButtons() DisableToolbarButtons() DisableAllToolbarButtons()" expressions="none" />

### Using the toolbar with a keyboard

Use Ctrl+B or Command+B to toggle bold. Press Alt+F10 to cycle through the available toolbars, use the arrow keys to move between tools and press Escape to return to the editor.

Opening a dialog preserves the selection or cursor position. When the dialog closes, focus returns to the button or dropdown that opened it on the main toolbar, or to the editor for a floating toolbar.

### Customizing floating toolbars

`FloatingToolbars()` sets the buttons for each node in the order Alt+F10 visits the toolbars. By default, only grids and tables have floating toolbars. The `paragraph` toolbar appears when users select paragraph text:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	FloatingToolbars([]forms.FloatingToolbar{
		{Node: "paragraph", Buttons: forms.Buttons("bold", "italic", "link")},
		{Node: "grid", Buttons: forms.Buttons("gridAddColumnBefore", "gridAddColumnAfter", "gridDeleteColumn", "gridDelete")},
		{Node: "table", Buttons: forms.Buttons(
			"tableAddColumnBefore", "tableAddColumnAfter", "tableDeleteColumn",
			"tableAddRowBefore", "tableAddRowAfter", "tableDeleteRow",
			"tableMergeCells", "tableSplitCell", "tableToggleHeaderRow", "tableToggleHeaderCell", "tableDelete",
		)},
	})
```

Pass `[]forms.FloatingToolbar{}` to remove floating toolbars or use `WithoutFloatingToolbars()` to restore the defaults.

<DynamicSetting language="go" methods="FloatingToolbars()" expressions="none" />

### Grouping toolbar buttons into dropdowns

Use `ToolbarButtonGroup` to put several buttons in a dropdown. Use `Icon()` to give the dropdown a fixed icon instead of the active tool's icon:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	ToolbarButtons(forms.ToolbarButtons{
		forms.NewToolbarButtonGroup("Style").
			Buttons([]string{"paragraph", "h2", "h3"}),
		forms.Buttons("bold", "italic", "link"),
	})
```

<DynamicSetting language="go" methods="Buttons()" expressions="none" />
<DynamicSetting language="go" methods="Icon()" expressions="server" />

### Using textual dropdown toolbar buttons

Use `TextualButtons(true)` on a `ToolbarButtonGroup` to show text labels beside the icons in its dropdown:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	ToolbarButtons(forms.ToolbarButtons{
		forms.NewToolbarButtonGroup("Style").
			Buttons([]string{"paragraph", "h2", "h3"}).
			TextualButtons(true),
		forms.Buttons("bold", "italic", "link"),
	})
```

<DynamicSetting language="go" methods="TextualButtons()" expressions="none" />

## Setting the height

The editor starts at `10rem` and grows with the content. Set a maximum height to scroll longer content inside the editor:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	MinHeight("12rem").
	MaxHeight("28rem")
```

<DynamicSetting language="go" methods="MinHeight() MaxHeight()" expressions="browser" />

## Keeping the toolbar visible

Use `StickyToolbar(true)` to keep the toolbar visible while scrolling the page:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	StickyToolbar(true)
```

<DynamicSetting language="go" methods="StickyToolbar()" expressions="browser" />

## Customizing text colors

Enable `textColor` to offer the default palette. Use `TextColors()` to replace it. A `TextColor` can have a separate dark mode color. Add `CustomTextColors(true)` to let users enter a hex color:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

var content = forms.NewRichContent().
	TextColors([]forms.TextColor{
		{Name: "brand", Label: "Brand", Color: "#123456", DarkColor: "#abcdef"},
		{Name: "#0369a1", Label: "Ocean"},
	}).
	CustomTextColors(true)

forms.NewRichEditor("body").
	RichContent(content).
	EnableToolbarButtons([]string{"textColor"})

infolists.NewTextEntry("body").
	RichContent(content)
```

Set `TextColors()` on an individual field or renderer to override the shared palette. Use `WithoutTextColors()` to inherit it again. Only the field accepts callbacks:

<DynamicSetting language="go" methods="TextColors()" expressions="none" />
<DynamicSetting language="go" methods="CustomTextColors()" expressions="server" />

## Attaching images

Use an [upload policy](upload-policies) on `RichContent` to share file access between the editor and the saved post. Images appear inline with text. The editor stores an image ID, alternative text and an optional width. It ignores image URLs in the document.

This example uses a private `local` disk with temporary URLs and an `attachments` table with an auto-incrementing integer ID, `user_id` and `path`:

```go
import (
	"strconv"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"go.laravel.com/auth"
	"go.laravel.com/db"
)

var policy = filament.NewUpload("post-images").
	Disk("local").
	Directory("post-images").
	AcceptedFileTypes("image/jpeg", "image/png").
	MaxSize(2048).
	ResolveExistingUsing(func(ctx *filament.Context, reference string) (string, error) {
		id, err := strconv.ParseInt(reference, 10, 64)
		if err != nil || id < 1 || strconv.FormatInt(id, 10) != reference {
			return "", nil
		}

		path, err := db.Table("attachments").
			Where("id", "=", id).
			Where("user_id", "=", auth.ID(ctx)).
			Value[string](ctx, "path")
		if db.IsNotFound(err) {
			return "", nil
		}

		return path, err
	}).
	PreviewURLUsing(func(ctx *filament.Context, file filament.UploadFile) (string, error) {
		return file.Disk.TemporaryURL(ctx, file.Path, 5*time.Minute)
	})

var content = forms.NewRichContent().
	Upload(policy)

forms.NewRichEditor("body").
	RichContent(content).
	SaveUploadedFileAttachmentUsing(func(ctx *filament.Context, reference string) (string, error) {
		path, err := ctx.CurrentUpload().Store(reference)
		if err != nil {
			return "", err
		}

		id, err := db.Table("attachments").InsertGetID(ctx, db.Values{
			"user_id": auth.ID(ctx),
			"path": path,
		})

		return strconv.FormatInt(id, 10), err
	}).
	ResizableImages(true)

infolists.NewTextEntry("body").
	RichContent(content)
```

`ResolveExistingUsing()` must authorize each ID, including IDs already in a saved document. Return `"", nil` to deny access. Filament checks the file before showing it and rejects a submission that references an inaccessible file.

`TextEntry` supplies the current context. When rendering elsewhere, use `html, err := content.Renderer(body).ToHTMLWithContext(ctx)`. Without a context, access or a preview URL, the renderer shows the escaped alternative text. `ToHTML()` always uses alternative text.

### Displaying public images

Use `Disk("public")` on the policy. In `PreviewURLUsing()`, return a public URL when `file.ExpiresAt.IsZero()` is true and a private temporary URL for new uploads.

The example only lets the uploader resolve an ID. For other readers, check that the image belongs to a post they can read. For guests, use `ScopeUsing()` on a separate display policy that isn't bound to an upload field.

### Validating uploaded images

The policy accepts JPEG and PNG files up to 12,288 KB by default. The example lowers the limit to 2,048 KB. You can also allow AVIF, BMP, GIF, ICO and WebP, but not SVG or non-image files.

Filament reads each distinct saved image to check these rules when displaying or submitting it. On a remote disk such as S3, each check downloads the file.

### Uploading and resizing images

Users can choose, paste or drop images. Select an image to replace it or edit its alternative text. Press **F2** on a selected image to open **Edit image**, even without a toolbar button.

With `ResizableImages(true)`, users can drag a corner or enter a whole number from 1 to 10,000 in the **Width (pixels)** field of the **Edit image** modal. Clear the field to reset the width. The height adjusts automatically to preserve the aspect ratio. Resizing only changes how the image is displayed, not the original file.

On a custom toolbar, include `attachFiles` or use `FileAttachments(true)` to allow pasting and dropping without a button. `FileAttachments(false)` prevents new uploads and removes the button from the default toolbar. Use `WithoutFileAttachments()` to follow the toolbar again. Modals and slide-overs keep the default button for editing existing images but don't accept new uploads.

Call `WithoutSaveUploadedFileAttachmentUsing()` to disable uploads and the replacement picker on a page too.

Users can still submit other attachment IDs that your resolver allows. To prevent substitutions, compare the submitted IDs with those in the saved document.

`WithoutUpload()` on the editor restores the shared policy. On `RichContent`, it removes that policy.

Use `UploadingFileMessage("Uploading photo…")` to change the progress message or `WithoutUploadingFileMessage()` to restore the default.

<DynamicSetting language="go" methods="FileAttachments()" expressions="none" />
<DynamicSetting language="go" methods="ResizableImages() UploadingFileMessage()" expressions="server" />

### Cleaning up attachments

Filament calls `SaveUploadedFileAttachmentUsing()` once per distinct new image in the field after validation succeeds. Return a permanent ID without the reserved `tmp:` or `stage:` prefix. Existing IDs stay unchanged.

If validation fails, users can retry with the same temporary upload until it expires. [Schedule cleanup](upload-policies#cleaning-up-files) for expired uploads, including abandoned edits. Your application must remove unused permanent files and attachment records if a later save fails or an image is removed from its last post.

## Reading the field before submission

Pass the field's raw state to `forms.NewRichContentRenderer(ctx.Get("body"))`. Use `ToArray()` to read the document or `ToText()` to read the text.

For custom frontend fields, see [Reusing the rich editor](../../../ui/docs/04-custom-fields.md#reusing-the-rich-editor) for the field's value format.

## Rendering rich content

Treat stored HTML and JSON as untrusted. `RichContentRenderer` keeps supported formatting, removes unsafe links and escapes text before rendering HTML:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

var content = forms.NewRichContent()
var body = "<h2>Studio hours</h2><p>Open <strong>Saturday</strong>.</p>"
var renderer = content.Renderer(body)

infolists.NewTextEntry("body").
	State(body).
	RichContent(content)
```

Use [TextEntry](../infolists/text-entry#rendering-html) with `RichContent()` for whole documents, including colors, alignment, grids and tables. For inline formatting with a plain text fallback, use [Text](../schemas/primes#rendering-html) with `schemas.NewText(renderer.ToHTML())`.

Both components support relative, HTTP(S), `mailto:` and `tel:` links allowed by the renderer. `RichContent()` preserves new-tab links. The `filament.HTMLString` returned by `ToHTML()` preserves the renderer's allowed links and new-tab settings.

Use `ToText()` for plain text or `ToArray()` for the document. Use `Content()` to replace the HTML or document, or `WithoutContent()` to clear it without changing the renderer's settings.

### Modifying nodes when rendering HTML

Use `ProcessNodesUsing()` to change nodes for HTML output only. For example, you can lower headings by one level without changing the stored document, `ToArray()` or `ToText()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

var html = forms.NewRichContentRenderer("<h2>Studio hours</h2>").
	ProcessNodesUsing(func(node map[string]any) {
		if node["type"] == "heading" {
			attributes := node["attrs"].(map[string]any)
			attributes["level"] = min(6, attributes["level"].(int)+1)
		}
	}).
	ToHTML()
```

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

## Using custom blocks

Register a `RichContentCustomBlock` on the shared content settings. Give the block a stable ID. Filament stores the ID and configuration, so changing the preview or the rendered HTML doesn't require updating existing documents.

```go
import (
	"html"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

type HeroBlock struct{}

var _ forms.RichContentCustomBlock = HeroBlock{}

func (HeroBlock) ID() string { return "hero" }

func (HeroBlock) Icon() string { return filament.HeroiconOutlinedPhoto }

func (HeroBlock) ConfigureEditorAction(action *actions.Action) *actions.Action {
	return action.Schema([]filament.Component{
		forms.NewTextInput("heading").
			Required(true).
			MaxLength(120),
	})
}

func (b HeroBlock) ToPreviewHTML(config map[string]any) string {
	return b.ToHTML(config, nil)
}

func (HeroBlock) ToHTML(config, data map[string]any) string {
	heading, ok := config["heading"].(string)
	if !ok {
		heading = "Welcome"
	}
	siteName, _ := data["siteName"].(string)

	return `<section class="hero"><h2>` + html.EscapeString(heading) + `</h2>` + html.EscapeString(siteName) + `</section>`
}

var content = forms.NewRichContent().
	CustomBlocks([]forms.RichContentCustomBlock{HeroBlock{}})

forms.NewRichEditor("body").
	RichContent(content)

infolists.NewTextEntry("body").
	RichContent(content)

var body = map[string]any{"type": "doc", "content": []any{
	map[string]any{"type": "customBlock", "attrs": map[string]any{
		"id": "hero", "config": map[string]any{"heading": "Summer workshops"},
	}},
}}

var markup = content.Renderer(body).ToHTML()
```

> [!CAUTION]
> Filament treats HTML returned by your registered block as application HTML. Treat `config` as untrusted even after saving. Check types, escape text with `html.EscapeString()`, validate URLs and authorize any record lookups in both methods.

Use `NewCustomBlock()` to group a block or pass additional data to `ToHTML()`. The editor doesn't receive this data. `Data()` accepts a `map[string]any` or a function that supplies it when the renderer encounters the block:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

func siteContent(hero forms.RichContentCustomBlock, siteName string) *forms.RichContent {
	return forms.NewRichContent().
		CustomBlocks([]forms.RichContentCustomBlock{
			forms.NewCustomBlock(hero).
				Group("Layout").
				Data(func() map[string]any {
					return map[string]any{"siteName": siteName}
				}),
		})
}
```

On the field or renderer, `CustomBlocks([]forms.RichContentCustomBlock{})` disables the shared blocks and `WithoutCustomBlocks()` restores them. Unregistered blocks produce no HTML.

If the field no longer registers a block or the user can't run its action, they can keep, move or remove existing copies. The form rejects new copies and changes to their settings. Use the `custom_block` key in [`ValidationMessages()`](validation#validation-messages) to change the error message.

In an action dialog, Filament checks existing blocks and mentions against the record, the server fill or a fixed default in a fixed schema. Load authorized content in a `FillForm()` callback instead of the field's `FillUsing()` callback.

Filament trusts the values your `FillForm()` callback returns. Don't return browser input. Use [a state expression](../actions/overview#collecting-input-before-running-an-action) to copy a draft value or [`FillFormFromArgument()`](../actions/overview#filling-a-form-from-an-argument) for opening arguments.

Form validation doesn't cover imports or direct API writes. Apply the same restrictions there.

Store large integer IDs in block settings as strings. JavaScript can round integers above `9007199254740991` when the user edits the document.

Only the field accepts a callback for the list of blocks. Return `nil, nil` to inherit the shared blocks, or an empty slice to disable them:

<DynamicSetting language="go" methods="CustomBlocks()" expressions="none" />

### Configuring the block form and preview

When a user selects or drags a block into the editor, Filament opens the [action form](../actions/overview#filling-a-form-from-an-argument) defined in `ConfigureEditorAction()`. Users can edit the block even if its saved settings are empty.

For a block without settings, return `action.RequiresConfirmation(true)` to ask before inserting it, or omit `ConfigureEditorAction()` to insert it immediately. Neither option shows an edit button. [Embedded actions](custom-fields#providing-default-modals) can't use `ValidateParentForm(true)`.

Implement `Label() string` to change the name derived from the ID, or `PreviewLabel(config map[string]any) string` to give each instance its own label. Return a [registered icon name](../../../ui/docs/10-icons.md) from `Icon() string`.

Without `ToPreviewHTML()`, the editor shows the label alone. Return `true` from `ShouldApplyProseStylingToPreview(config map[string]any) bool` to use the editor's typography inside the preview.

Previews keep the CSS classes on [supported elements](../../../ui/docs/03-custom-components.md#rendering-formatted-content), but show links and expandable sections as non-interactive content.

### Customizing the blocks panel

The **Blocks** button opens a list. If you set your own toolbar buttons, include `customBlocks`. Use `Group()` to organize blocks under headings. Ungrouped blocks appear first.

After registering your blocks, you can customize how the editor shows them:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	ActivePanel("customBlocks").
	SearchableCustomBlocks(true).
	CustomBlocksGrid(true).
	StickyPanels(true).
	MinimalCustomBlockControls(true)
```

`ActivePanel("customBlocks")` opens the panel on load. `SearchableCustomBlocks(true)` matches block and group labels. `CustomBlocksGrid(true)` replaces the list with a grid, and `StickyPanels(true)` keeps the panel in view as you scroll.

`MinimalCustomBlockControls(true)` hides the visible header on blocks with previews. Pass `false` to turn off any of these switches or use `WithoutActivePanel()` to start with the panel closed.

<DynamicSetting language="go" methods="ActivePanel() SearchableCustomBlocks() CustomBlocksGrid() StickyPanels() MinimalCustomBlockControls()" expressions="browser" />

## Using merge tags

Use `MergeTags()` to offer placeholders. Users can type `{{` to search by name or label, or open **Merge tags** and click or drag a tag into the document.

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	MergeTags([]forms.MergeTag{
		{ID: "name", Label: "Customer name"},
		{ID: "today", Label: "Today"},
	}).
	ActivePanel("mergeTags").
	NoMergeTagSearchResultsMessage("No matching placeholders.")
```

Omit `Label` to use the ID as the label. If you customize the toolbar, include `mergeTags` to keep the panel button.

<DynamicSetting language="go" methods="MergeTags()" expressions="none" />
<DynamicSetting language="go" methods="NoMergeTagSearchResultsMessage()" expressions="browser" />

### Rendering content with merge tags

Set the replacement values on `RichContent` and use `MergeTagLabels()` for the names users see in the editor. The field saves the tag ID. The renderer calls a function only if the document uses its tag.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/date"
)

func messageContent(ctx *filament.Context) *forms.RichContent {
	return forms.NewRichContent().
		MergeTags([]forms.MergeTagValue{
			forms.NewMergeTagValue("name", "Ada Brooks"),
			forms.NewMergeTagValue("today", func() string { return date.Now(ctx).Format("Jan 2, 2006") }),
		}).
		MergeTagLabels([]forms.MergeTag{
			{ID: "name", Label: "Customer name"},
			{ID: "today", Label: "Today"},
		})
}
```

Pass the same settings to `forms.NewRichEditor("body").RichContent(content)` and `content.Renderer(body).ToHTML()`. Only register values the reader may see. A stored document can reference any tag by ID, even if you hide it from the picker.

Filament escapes text. Return `filament.HTMLString` for trusted application HTML and escape user input in it.

You may override the replacements with `MergeTags()` on the renderer. `ToArray()` includes the replacements, so save the submitted field value instead. An unknown tag renders as empty text.

## Using mentions

Register a `MentionProvider` for each unique trigger. Merge tags reserve `{{` when enabled. `Items()` sends the options to the browser so users can filter them as they type:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

var content = forms.NewRichContent().
	Mentions([]*forms.MentionProvider{
		forms.NewMentionProvider("@").
			Items([]forms.MentionItem{{ID: "1", Label: "Ada Brooks"}, {ID: "2", Label: "Lin Chen"}}).
			ExtraAttributes(map[string]string{"class": "author"}),
		forms.NewMentionProvider("#").
			Items([]forms.MentionItem{{ID: "news", Label: "News"}, {ID: "events", Label: "Events"}}),
	})

forms.NewRichEditor("body").
	RichContent(content)
```

Use `Mentions()` on the editor or renderer to replace the shared providers. For both `Mentions()` and `MergeTags()`, pass an empty slice to disable the shared setting or call `WithoutMentions()` or `WithoutMergeTags()` to inherit it again. A field callback returning `nil` also inherits the shared setting.

<DynamicSetting language="go" methods="Mentions() Items() ExtraAttributes()" expressions="none" />

### Searching mentions from the database

For larger lists, return ordered suggestions from `GetSearchResultsUsing()` and a map of IDs to labels from `GetLabelsUsing()`. Restrict **both queries** to records the current user may see. For example, if the panel scopes `models.User` to the current workspace and members may mention each other:

```go
import (
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

var people = forms.NewMentionProvider("@").
	GetSearchResultsUsing(func(ctx *filament.Context, search string) ([]forms.MentionItem, error) {
		members, err := ctx.NewQuery[models.User]()
		if err != nil {
			return nil, err
		}
		users, err := members.WhereLike("name", "%"+search+"%", false).
			OrderBy("name").
			Limit(10).
			Get(ctx)
		var items []forms.MentionItem
		for _, user := range users {
			items = append(items, forms.MentionItem{ID: strconv.FormatInt(user.ID, 10), Label: user.Name})
		}

		return items, err
	}).
	GetLabelsUsing(func(ctx *filament.Context, ids []string) (map[string]string, error) {
		members, err := ctx.NewQuery[models.User]()
		if err != nil {
			return nil, err
		}
		var keys []int64
		for _, id := range ids {
			if key, err := strconv.ParseInt(id, 10, 64); err == nil {
				keys = append(keys, key)
			}
		}
		users, err := members.WhereIn("id", keys).
			Get(ctx)
		labels := map[string]string{}
		for _, user := range users {
			labels[strconv.FormatInt(user.ID, 10)] = user.Name
		}

		return labels, err
	}).
	URL(func(ctx *filament.Context, id, label string) (string, error) {
		return "/users/" + id, nil
	})
```

Register `people` with `Mentions([]*forms.MentionProvider{people})`. Filament requests up to 100 distinct IDs at a time per trigger. You may customize the messages with `SearchPrompt()`, `SearchingMessage()`, `NoItemsMessage()` and `NoSearchResultsMessage()`.

### Rendering content with mentions

Use the same `RichContent` when [displaying the document](#rendering-rich-content). Filament stores the trigger and ID, looks up the current label and calls `URL()` only for a resolved mention. The same [link protocols](#sharing-the-content-settings) apply.

`TextEntry` supplies the current context. Elsewhere, use `ToHTMLWithContext(ctx)` or `ToTextWithContext(ctx)` to resolve provider callbacks. Without a context, only fixed items supply labels and mentions have no links.

If a mention is no longer available, Filament shows the trigger and ID without a link. Users can keep, move or remove that mention, but they can't add another copy.

## Validating the content

`Required(true)` rejects a document containing only empty paragraphs. Images, tables, grids, details, horizontal rules, custom blocks, merge tags, mentions and plugin nodes count as content even without text.

`MinLength()`, `MaxLength()` and `Length()` count the text, including image alternative text, line breaks and mention triggers and IDs. They exclude formatting and merge tag replacements.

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

In a model factory, generate the settings that the [block form](#using-custom-blocks) accepts. For example, call `postBody(fake)` from your `factory.New()` callback to give the `hero` block a short heading:

```go
import "go.laravel.com/factory"

func postBody(fake *factory.Faker) map[string]any {
	return map[string]any{"type": "doc", "content": []any{
		map[string]any{"type": "customBlock", "attrs": map[string]any{
			"id": "hero", "config": map[string]any{"heading": fake.Words(4)},
		}},
		map[string]any{"type": "paragraph", "content": []any{
			map[string]any{"type": "text", "text": fake.Paragraph()},
		}},
	}}
}
```

For a template, use a registered merge tag ID and an ID your mention provider can resolve. For example, with the `name` tag and the `@` provider above:

```go
var paragraph = map[string]any{"type": "paragraph", "content": []any{
	map[string]any{"type": "text", "text": "Hello "},
	map[string]any{"type": "mergeTag", "attrs": map[string]any{"id": "name"}},
	map[string]any{"type": "text", "text": ", please contact "},
	map[string]any{"type": "mention", "attrs": map[string]any{"char": "@", "id": "2"}},
}}
```

## Extending the rich editor

Use `Tools()` to define a button and `EnableToolbarButtons()` to show it. [Register the handler](../../../ui/docs/04-custom-fields.md#registering-rich-editor-tools) under the same name in your frontend. Use `Toggle(true)` for a button that indicates whether formatting is active:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRichEditor("body").
	Tools([]*forms.RichEditorTool{
		forms.NewRichEditorTool("title").
			Label("Title").
			ActiveKey("heading").
			ActiveOptions(map[string]any{"level": 2}).
			Toggle(true),
	}).
	EnableToolbarButtons([]string{"title"})
```

Use `DisabledWhenNotActive(true)` to make a tool available only when its formatting is active. Use `ActiveStyling(false)` to turn off the visual highlight. Set `Icon()` and `HiddenLabel(false)` to show both an icon and a label.

<DynamicSetting language="go" methods="Tools() Label() ActiveKey() ActiveOptions() Toggle() DisabledWhenNotActive() ActiveStyling() HiddenLabel()" expressions="none" />
<DynamicSetting language="go" methods="Icon()" expressions="server" />

### Opening a dialog from a tool

Use `Action()` to open a [modal](../actions/modals) by name. Return the validated values from `ApplyUsing()` to the registered handler:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewRichEditor("body").
	Tools([]*forms.RichEditorTool{
		forms.NewRichEditorTool("citation").
			Action("citation"),
	}).
	EnableToolbarButtons([]string{"citation"}).
	Surface("citation", schemas.NewModal().
		Heading("Citation").
		Schema(filament.NewSchema(
			forms.NewForm("source").
				Schema(filament.NewSchema(
					forms.NewTextInput("author").
						Required(true).
						MaxLength(100),
				)),
		)).
		ApplyUsing("source", func(ctx *filament.Context, data map[string]any, _ any) (map[string]any, error) {
			return data, nil
		}))
```

<DynamicSetting language="go" methods="Action()" expressions="none" />

### Registering a plugin

Use `RichContentPlugin` to share TipTap extensions, tools and dialogs. Register the plugin on `RichContent` so the editor and renderer both recognize the new formatting. This example pairs a Go mark with a [registered JavaScript extension](../../../ui/docs/04-custom-fields.md#registering-rich-editor-extensions) for keyboard shortcuts:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type KeyboardPlugin struct{}

var _ forms.RichContentPlugin = KeyboardPlugin{}

func (KeyboardPlugin) TipTapGoExtensions() []forms.TipTapExtension {
	return []forms.TipTapExtension{{Name: "keyboard", Tag: "kbd", Mark: true}}
}

func (KeyboardPlugin) TipTapJSExtensions() []string {
	return []string{"keyboard"}
}

func (KeyboardPlugin) EditorTools() []*forms.RichEditorTool {
	return []*forms.RichEditorTool{
		forms.NewRichEditorTool("keyboard").
			Toggle(true),
	}
}

func (KeyboardPlugin) EditorActions() map[string]filament.Surface {
	return nil
}

var content = forms.NewRichContent().
	Plugins([]forms.RichContentPlugin{KeyboardPlugin{}})

forms.NewRichEditor("body").
	RichContent(content).
	EnableToolbarButtons([]string{"keyboard"})

var html = content.Renderer("<p>Press <kbd>Enter</kbd>.</p>").ToHTML()
```

`EditorActions()` returns modals keyed by action name. To change the toolbar from a plugin, implement `forms.HasToolbarButtons` and return the buttons from `EnabledToolbarButtons()` and `DisabledToolbarButtons()`.

You may also call `Plugins()` on an individual field or renderer to add plugins after the shared ones. Only the field accepts a callback:

<DynamicSetting language="go" methods="Plugins()" expressions="none" />

Declared text attributes may contain punctuation, such as `ABC/123` or `O'Reilly`. Use nonempty values up to 256 UTF-8 bytes without control characters.

Treat document attributes as user input. The default renderer escapes their values. In `RenderHTML`, use `html.EscapeString()` for values you interpolate into HTML and validate link destinations. Never put executable JavaScript or extension URLs in the field settings.

---
title: Builder
---

## Introduction

The builder lets users combine different types of blocks in any order. For example, an article might have a heading, several paragraphs and an image. If every item has the same fields, use a [repeater](repeater) instead.

Give each block a unique name and its own `Schema()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewBuilder("body").
	Blocks([]*forms.BuilderBlock{
		forms.NewBuilderBlock("heading").
			Schema([]filament.Component{
				forms.NewTextInput("text").
					Required(true),
			}),
		forms.NewBuilderBlock("paragraph").
			Schema([]filament.Component{
				forms.NewTextarea("text").
					Required(true),
			}),
	})
```

<DynamicSetting language="go" methods="Blocks() Schema()" expressions="none" />

The builder starts empty. It fills and submits an ordered list of blocks, each with a `type` and the `data` from that block's fields:

```json
[
    { "type": "heading", "data": { "text": "Opening hours" } },
    { "type": "paragraph", "data": { "text": "Open every day from 9 to 5." } }
]
```

Use a JSON column to store the list in one attribute. When you display the content, escape text and sanitize any HTML you render.

## Laying out a block's fields

Use `Columns(2)` on a block to arrange its fields in two columns at the `lg` breakpoint. Use `Dense(true)` to halve the gap between fields or `Gap(false)` to remove it.

[Dynamic grid settings](../schemas/layouts#changing-the-grid-with-form-state) read the block's fields, including in the preview editor. Use `WithoutGap()` or `WithoutDense()` to restore the schema's spacing settings.

<DynamicSetting language="go" methods="Columns()" expressions="browser" />
<DynamicSetting language="go" methods="Gap() Dense()" expressions="none" />

## Setting a block's label and icon

Filament generates each label from the block name. Use `Label()` and `Icon()` to customize the picker, and `BlockIcons(true)` to show the icons in block headers too:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewBuilder("body").
	Blocks([]*forms.BuilderBlock{
		forms.NewBuilderBlock("heading").
			Label("Section heading").
			Icon(filament.HeroiconOutlinedH1).
			Schema([]filament.Component{forms.NewTextInput("text")}),
	}).
	BlockIcons(true)
```

Use `TranslateLabel(true)` to translate the resolved label in the current locale. Use `HiddenLabel(true)` on a block to hide its label in the header but keep it in the picker. `WithoutIcon()` removes the icon from both places.

<DynamicSetting language="go" methods="Label() TranslateLabel() HiddenLabel() Icon() BlockIcons()" expressions="server" />

### Labelling builder items based on their content

The label callback runs beside the builder for the picker and inside each block's data for its header. Make the field [live](live-updates) to update the label as the user types:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewBuilderBlock("heading").
	Schema([]filament.Component{
		forms.NewTextInput("text").
			Live(true),
	}).
	Label(func(ctx *filament.Context) (string, error) {
		if ctx.ItemKey() == "" {
			return "Heading", nil
		}

		return ctx.String("text"), nil
	})
```

`ctx.ItemKey()` and `ctx.ItemIndex()` return the block's stable key and zero-based position. In the picker they return `""` and `-1`.

### Numbering builder items

Filament numbers items in order. Use `BlockNumbers(false)` to hide the numbers, `TruncateBlockLabel(false)` to let labels wrap, `BlockLabels(false)` to hide the labels or `BlockHeaders(false)` to hide the entire header, including its actions.

<DynamicSetting language="go" methods="BlockNumbers() TruncateBlockLabel() BlockLabels() BlockHeaders()" expressions="browser" />

## Previewing blocks

Use `BlockPreviews(true)` to add and edit blocks in a modal. Pass the name of a [registered React preview](../../../ui/docs/04-custom-fields.md#previewing-builder-blocks) to `Preview()`. Blocks without a preview show their fields inline. Use `WithoutPreview()` to remove a block's preview.

If a block needs [file uploads](file-upload), leave `BlockPreviews()` off. Users can only upload files inline.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewBuilder("body").
	Blocks([]*forms.BuilderBlock{
		forms.NewBuilderBlock("heading").
			Schema([]filament.Component{forms.NewTextInput("text")}).
			Preview("heading"),
	}).
	BlockPreviews(true)
```

<DynamicSetting language="go" methods="Preview()" expressions="none" />
<DynamicSetting language="go" methods="BlockPreviews()" expressions="server" />

### Interacting with block previews

Clicking a preview opens its editor. Call `BlockPreviewsAreInteractive(true)` after `BlockPreviews(true)` to let users interact with links and buttons in a preview and open the editor with the Edit button instead. Calling `BlockPreviews()` again resets interactivity.

<DynamicSetting language="go" methods="BlockPreviewsAreInteractive()" expressions="browser" />

## Adding and deleting items

Users can add blocks at the end or between two items. Customize the buttons with `AddActionLabel()`, `AddBetweenActionLabel()` and `AddActionAlignment()`.

Use `Addable(false)`, `AddBetween(false)` or `Deletable(false)` to disable the corresponding actions. `LabelBetweenItems()` shows text where the insert button is unavailable, for example after `AddBetween(false)`.

These settings and `Reorderable()` control the built-in actions. If your application restricts changes to the submitted list, compare it with the original and authorize those changes before saving.

<DynamicSetting language="go" methods="AddActionLabel() AddBetweenActionLabel() AddActionAlignment() LabelBetweenItems() Addable() AddBetween() Deletable()" expressions="browser" />

## Reordering items

Drag a block by its handle or focus the handle, press Space, use the arrow keys and press Space again to drop it. Press Escape to cancel. You may also enable move buttons:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewBuilder("body").
	Blocks([]*forms.BuilderBlock{
		// ...
	}).
	ReorderableWithButtons(true).
	ReorderableWithDragAndDrop(false)
```

Use `Reorderable(false)` to disable reordering. When users reorder blocks, hidden blocks follow the visible ones in their original relative order.

<DynamicSetting language="go" methods="Reorderable() ReorderableWithButtons() ReorderableWithDragAndDrop()" expressions="browser" />

## Collapsing and cloning items

Use `Collapsible(true)` to let users collapse individual blocks or all blocks together. Use `Collapsed(true)` to start with them collapsed. Enable `Cloneable(true)` to let users duplicate a block with its current values.

<DynamicSetting language="go" methods="Collapsible() Collapsed() Cloneable()" expressions="browser" />

## Customizing the block picker

### Grouping blocks

Pass a group label and its blocks to `forms.NewBuilderBlockGroup()`. Configure settings such as `Authorize()` on the individual blocks, not the group. Ungrouped blocks appear first:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewBuilder("body").
	Blocks([]*forms.BuilderBlock{
		forms.NewBuilderBlockGroup("Text",
			forms.NewBuilderBlock("heading").
				Schema([]filament.Component{forms.NewTextInput("text")}),
			forms.NewBuilderBlock("paragraph").
				Schema([]filament.Component{forms.NewTextarea("text")}),
		),
		forms.NewBuilderBlockGroup("Media",
			forms.NewBuilderBlock("image").
				Schema([]filament.Component{forms.NewTextInput("url")}),
		),
	}).
	BlockPickerColumns(filament.Columns{"md": 2})
```

### Changing the number of columns and width

The picker uses one column by default. `BlockPickerColumns(2)` switches to two columns at the `lg` breakpoint. Pass `filament.Columns` to choose breakpoints as shown above. The picker sets its width from the largest column count unless you specify a `BlockPickerWidth()`, such as `filament.WidthTwoExtraLarge`.

<DynamicSetting language="go" methods="BlockPickerColumns()" expressions="none" />
<DynamicSetting language="go" methods="BlockPickerWidth()" expressions="browser" />

### Searching blocks

Use `Searchable(true)` to filter the available blocks by label as the user types:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewBuilder("body").
	Blocks([]*forms.BuilderBlock{
		// ...
	}).
	Searchable(true).
	SearchPrompt("Find a block").
	NoSearchResultsMessage("No matching blocks.")
```

<DynamicSetting language="go" methods="Searchable() SearchPrompt() NoSearchResultsMessage()" expressions="browser" />

## Controlling block visibility and access

`Hidden()` and `Visible()` control which blocks the user sees. Hiding a block keeps existing items in the form. To restrict who can use a block, use `Authorize()` with a boolean or a callback returning `(bool, error)` or `error`:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
)

forms.NewBuilderBlock("promotion").
	Authorize(func(ctx *filament.Context) error {
		return auth.Allow(auth.User[models.User](ctx).IsAdmin)
	}).
	Schema([]filament.Component{forms.NewTextInput("headline")})
```

Return `nil` to allow access or a `*auth.Denial` to preserve the denial's message and status. Filament omits denied types from the picker and checks access again when loading or submitting their data. Only include blocks the current user may access when filling the form.

<DynamicSetting language="go" methods="Hidden() Visible()" expressions="server" />
<DynamicSetting language="go" methods="Authorize()" expressions="none" />

## Limiting the number of items

Set `MaxItems()` on a block to limit that type. Set `MinItems()` and `MaxItems()` on the builder to validate the total:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewBuilder("body").
	Blocks([]*forms.BuilderBlock{
		forms.NewBuilderBlock("heading").
			Schema([]filament.Component{forms.NewTextInput("text")}).
			MaxItems(1),
		forms.NewBuilderBlock("paragraph").
			Schema([]filament.Component{forms.NewTextarea("text")}),
	}).
	MinItems(1).
	MaxItems(10)
```

`MaxItems(0)` prevents a block type from being used. On the builder, `MaxItems(0)` leaves the total unlimited.

Use `WithoutMinItems()` and `WithoutMaxItems()` on the builder to remove total limits, or `WithoutMaxItems()` on a block to remove its limit. The [processing limits](repeater#limiting-item-processing) apply separately, even when validation is disabled.

On the builder, both limits can follow changes in the browser:

<DynamicSetting language="go" methods="MinItems() MaxItems()" expressions="browser" />

On a block, Filament evaluates the limit on the server:

<DynamicSetting language="go" methods="MaxItems()" expressions="server" />

## Accessing parent field values

Inside a block's fields, `ctx.Get("text")` reads a sibling in the same block. For `body.first.data.text`, `ctx.Get("../../../language")` reads `language` beside `body`. Use `ctx.Get("/language")` to start from the form root.

The `Blocks()` callback runs beside the builder. The `Schema()` callback runs inside the block's `data`. In `Deletable()` and `Cloneable()` callbacks, use `ctx.Get("type")` and `ctx.Get("data.text")` to read the current item.

The preview editor has its own form. Filament chooses its schema from the original block data, or empty data for a new block. Use field visibility to respond to edits inside the modal. Inside its fields, the last entry in `ctx.AncestorDrafts()` holds the parent form's unvalidated draft.

## Lazy loading block schemas

Pass a [lazy schema](../schemas/overview#lazy-loading-a-child-schema) to `Schema()` to defer rendering the block's fields until the item is visible. Filament still fills and validates the fields:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewBuilderBlock("paragraph").
	Schema(filament.NewSchema(forms.NewTextarea("text")).
		LazyLoaded(true))
```

## Customizing the builder item actions

Customize the [item actions](repeater#customizing-the-repeater-item-actions) as you would on a repeater. Use `EditAction()` for the preview editor. For example, to ask before deleting a block:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewBuilder("body").
	Blocks([]*forms.BuilderBlock{
		// ...
	}).
	DeleteAction(func(action *actions.Action) *actions.Action {
		return action.RequiresConfirmation(true)
	})
```

In an [extra item action](repeater#adding-extra-item-actions-to-a-repeater), `ctx.Get("type")` reads the block type and `ctx.Get("data.text")` reads a field. `ctx.ParentRepeaterItemState()` validates and returns the block's submitted fields. Use `ctx.ParentRepeaterItemStateSnapshot()` to read them without validation.

Each call to `ExtraItemActions()` on a builder adds to the previous actions. A later action with the same name replaces the earlier one in place.

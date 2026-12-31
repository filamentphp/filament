---
title: Color entry
---

## Introduction

A color entry displays a read-only swatch. Use a HEX, HSL, RGB or RGBA value, such as `#6366f1`, `hsl(210 50% 40%)`, `rgb(16, 185, 129)` or `rgba(245, 158, 11, 0.8)`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewColorEntry("brand_color").
	Label("Brand color").
	Default("#6366f1")
```

Screen readers use the swatch's `Tooltip()` if you set one, or the color value itself. Filament checks the color before painting the swatch. An unsafe value leaves the swatch unpainted. Use `Placeholder()` for a missing value when you don't want a default color.

Use `infolists.NewColorEntryFromAttribute(models.BrandColor)` to build an entry from a [record attribute](../resources/attributes#building-components-from-attributes).

## Allowing the color to be copied to the clipboard

Use `Copyable(true)` to let users copy the original value by clicking the swatch or pressing Enter or Space. Customize the confirmation with `CopyMessage()`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewColorEntry("brand_color").
	Copyable(true).
	CopyMessage("Brand color copied")
```

Copying requires a secure (HTTPS) connection. If the browser can't copy the value, Filament shows and announces an error. If you also set a URL or action, clicking the swatch copies the value and follows the link or runs the action.

<DynamicSetting language="go" methods="Copyable() CopyMessage()" expressions="browser" />

To copy different text without changing the swatch, use `CopyableState()`. Use `WithoutCopyableState()` to restore the original value:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewColorEntry("brand_color").
	Copyable(true).
	CopyableState(func(ctx *filament.Context) (string, error) {
		return "Brand: " + ctx.EntryState().(string), nil
	})
```

With a custom copy value, the swatch and the copied text update together on the server. Use a [live field](overview#updating-an-entry-from-a-live-field) to refresh them as the user types.

<DynamicSetting language="go" methods="CopyableState()" expressions="none" />

## Listing multiple values

Pass a slice of colors to display a palette. Swatches wrap by default. Use `Wrap(false)` to keep them on one line:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewColorEntry("palette").
	State([]string{"#6366f1", "#10b981", "#f59e0b"}).
	Tooltip(func(ctx *filament.Context) (string, error) {
		return ctx.EntryState().(string), nil
	}).
	Copyable(true).
	Wrap(false)
```

<DynamicSetting language="go" methods="Wrap()" expressions="browser" />

If the colors are stored in one string, use `Separator("|")` to split a value like `#6366f1|rgb(16, 185, 129)`.

Empty items keep their places in the palette. The separator only splits the original value, not the default.

Filament evaluates the tooltip and copy settings for each swatch on the server with the color as `ctx.EntryState()`. A URL or action applies to the whole palette.

When reading a list from a [resource relationship](overview#reading-a-resource-record) such as `variants.color`, use `DistinctList(true)` to show each color once, in order of first appearance. This doesn't affect other lists, strings split with `Separator()`, or values supplied by `State()` or `Default()`.

<DynamicSetting language="go" methods="Separator() DistinctList()" expressions="none" />

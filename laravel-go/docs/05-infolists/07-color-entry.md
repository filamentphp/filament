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

Filament checks the color before painting the swatch. Screen readers announce the color, with the swatch's `Tooltip()` as its description. An unsafe value leaves the swatch unpainted, and the tooltip names it instead. Use `Placeholder()` for a missing value when you don't want a default color.

Use `infolists.NewColorEntryFromAttribute(models.BrandColor)` to build an entry from a [record attribute](../resources/attributes#building-components-from-attributes).

## Allowing the color to be copied to the clipboard

Use `Copyable(true)` to let users copy the original value by clicking the swatch or pressing Enter or Space. Customize the confirmation with `CopyMessage()`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewColorEntry("brand_color").
	Copyable(true).
	CopyMessage("Brand color copied")
```

Copying requires a secure connection (HTTPS). If copying fails, Filament shows and announces an error.

Screen readers announce each copyable swatch as a button unless you set a URL or action on the entry. In that case, clicking a swatch also copies its value, while activating the link or action with the keyboard does not.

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
		color, _ := ctx.EntryState().(string)

		return "Brand: " + color, nil
	})
```

When you set a custom copy value or use a callback for the tooltip or copy settings, the swatch updates on the server. Use a [live field](overview#updating-an-entry-from-a-live-field) to refresh it as the user types.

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
		color, _ := ctx.EntryState().(string)

		return color, nil
	}).
	Copyable(true).
	Wrap(false)
```

<DynamicSetting language="go" methods="Wrap()" expressions="browser" />

If the colors are stored in one string, use `Separator("|")` to split a value like `#6366f1|rgb(16, 185, 129)`. The separator only splits the original value, not the default. Empty items keep their places in the palette but can't be copied.

<DynamicSetting language="go" methods="Separator()" expressions="none" />

Filament evaluates the tooltip and copy settings for each swatch on the server with the color as `ctx.EntryState()`. A URL or action applies to the whole palette.

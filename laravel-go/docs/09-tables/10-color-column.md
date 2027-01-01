---
title: Color column
---

## Introduction

The color column shows a swatch for a CSS color, typically entered using a color picker, such as a HEX, RGB, HSL or OKLCH value:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewColorColumn("color")
```

The browser paints only literal CSS colors. Any other value leaves its swatch empty. Screen readers announce each swatch's color.

Use `tables.NewColorColumnFromAttribute(models.LabelColor)` to build the column from a [record attribute](../resources/attributes#building-components-from-attributes).

## Displaying several colors

A color column displays a list, including a `db.JSON` list, as a row of swatches. A blank item keeps its place as an empty swatch:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewColorColumn("palette")
```

Callbacks such as `Tooltip()` and `Copyable()` run once for each color and read it with `ctx.ColumnState()`. They read the row with `ctx.ColumnRecord()`, which holds other attributes once you load them with [`Requires()`](overview#loading-attributes-for-a-calculation).

You may split a text value into several colors using `Separator()`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewColorColumn("palette").
	Separator(",")
```

<DynamicSetting language="go" methods="Separator()" expressions="none" />

### Wrapping multiple color blocks

Swatches stay on one line by default. Use `Wrap()` to let them wrap when they don't fit:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewColorColumn("palette").
	Wrap(true)
```

The column's label affects how wide it is, so you may need a shorter or hidden label to wrap more tightly.

<DynamicSetting language="go" methods="Wrap()" expressions="server" />

## Setting a default value

Use `Default()` to display a color when the record's value is `nil`, blank text or an empty list:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewColorColumn("color").
	Default("#6b7280")
```

<DynamicSetting language="go" methods="Default()" expressions="none" />

## Displaying a placeholder

Use `Placeholder()` to display muted text in an empty cell, and `EmptyTooltip()` to explain the placeholder on hover and keyboard focus:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewColorColumn("accent").
	Placeholder("No accent").
	EmptyTooltip("Choose an accent on the edit page")
```

<DynamicSetting language="go" methods="Placeholder() EmptyTooltip()" expressions="server" />

## Adding a tooltip

Use `Tooltip()` to describe each swatch on hover and keyboard focus:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewColorColumn("color").
	Tooltip(func(ctx *filament.Context) (string, error) {
		return fmt.Sprintf("Brand color %v", ctx.ColumnState()), nil
	})
```

<DynamicSetting language="go" methods="Tooltip()" expressions="server" />

## Allowing the color to be copied to the clipboard

Use `Copyable()` to let the user click a swatch to copy its value to the clipboard. You may customize the confirmation message using `CopyMessage()`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewColorColumn("color").
	Copyable(true).
	CopyMessage("Color copied")
```

Copying doesn't open the record. A [clickable cell](overview#making-cells-clickable) opens its URL or runs its action instead of copying. `CopyableState()` changes the copied text. Copying needs a secure (HTTPS) connection.

<DynamicSetting language="go" methods="Copyable() CopyMessage()" expressions="server" />

<DynamicSetting language="go" methods="CopyableState()" expressions="none" />

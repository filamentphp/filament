---
title: Icon column
---

## Introduction

Icon columns render an [icon](../../../ui/docs/10-icons.md) representing the state of the column:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewIconColumn("status").
	Icon(func(ctx *filament.Context) (string, error) {
		switch ctx.ColumnState() {
		case "reviewing":
			return filament.HeroiconOutlinedClock, nil
		case "published":
			return filament.HeroiconOutlinedCheckCircle, nil
		}

		return filament.HeroiconOutlinedPencil, nil
	})
```

A value without an icon displays nothing. Screen readers read the icon's [tooltip](#adding-a-tooltip) if you set one. Otherwise, they read the localized “Yes” or “No” for a boolean, the enum label or the value itself.

<DynamicSetting language="go" methods="Icon()" expressions="server" />

Use `tables.NewIconColumnFromAttribute(models.TaskStatus)` to build a column from a [record attribute](../resources/attributes#building-components-from-attributes). An [enum](../resources/enums#displaying-enum-values) can supply the icon and color. Override either with `Icon()` or `Color()`, or use `WithoutIcon()` or `WithoutColor()` to ignore that enum setting.

## Customizing the color

Icons are gray by default. You may change the [color](../schemas/primes#coloring-text) using `Color()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewIconColumn("status").
	Color(func(ctx *filament.Context) (filament.Color, error) {
		switch ctx.ColumnState() {
		case "draft":
			return filament.ColorInfo, nil
		case "reviewing":
			return filament.ColorWarning, nil
		case "published":
			return filament.ColorSuccess, nil
		}

		return filament.ColorGray, nil
	})
```

<DynamicSetting language="go" methods="Color()" expressions="server" />

## Customizing the size

The default size is `filament.IconSizeLarge`. You may also use `IconSizeExtraSmall`, `IconSizeSmall`, `IconSizeMedium`, `IconSizeExtraLarge` or `IconSizeTwoExtraLarge`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewIconColumn("status").
	Size(filament.IconSizeMedium)
```

<DynamicSetting language="go" methods="Size()" expressions="server" />

## Handling booleans

Use `Boolean(true)` to display a green check for true and a red cross for false:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewIconColumn("is_featured").
	Boolean(true)
```

A `bool` value, such as a model's `bool` or `*bool` field, displays the check or cross without `Boolean(true)`. Other values, such as the integers `1` and `0`, need `Boolean(true)`. Use `Boolean(false)` to turn this off.

An empty value uses the [default or placeholder](text-column#setting-a-default-value). `false`, `0` and `"0"` display the cross.

<DynamicSetting language="go" methods="Boolean()" expressions="server" />

### Customizing the boolean icons

Use `TrueIcon()` and `FalseIcon()` to change the icon for each state. These methods enable boolean mode and apply when neither `Icon()` nor the enum supplies an icon:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewIconColumn("is_featured").
	TrueIcon(filament.HeroiconOutlinedCheckBadge).
	FalseIcon(filament.HeroiconOutlinedXMark)
```

Use `WithoutTrueIcon()` or `WithoutFalseIcon()` to hide that icon.

<DynamicSetting language="go" methods="TrueIcon() FalseIcon()" expressions="server" />

### Customizing the boolean colors

Use `TrueColor()` and `FalseColor()` to change the default `filament.ColorSuccess` and `filament.ColorDanger` colors. These methods enable boolean mode and apply when neither `Color()` nor the enum supplies a color:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewIconColumn("is_featured").
	TrueColor(filament.ColorInfo).
	FalseColor(filament.ColorGray)
```

<DynamicSetting language="go" methods="TrueColor() FalseColor()" expressions="server" />

## Adding a tooltip

Use `Tooltip()` to show text on hover and keyboard focus. Screen readers read it in place of the icon's value:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewIconColumn("is_verified").
	Tooltip(func(ctx *filament.Context) (string, error) {
		if ctx.ColumnState() == true {
			return "Verified", nil
		}

		return "Awaiting verification", nil
	})
```

A cell with its own [URL or action](overview#making-cells-clickable) doesn't show the tooltip, but screen readers still read it as the cell's name.

<DynamicSetting language="go" methods="Tooltip()" expressions="server" />

## Wrapping multiple icons

A slice of values displays one icon for each nonblank value. `Icon()`, `Color()`, `Size()`, `Tooltip()` and `Boolean()` callbacks run once for each value and read it with `ctx.ColumnState()`. Use `Wrap(true)` to let the icons wrap when they don't fit on one line, or `ListWithLineBreaks(true)` to put each on its own line:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewIconColumn("checks").
	Wrap(true)
```

The column label affects the width available for wrapping, so a shorter label wraps more tightly.

<DynamicSetting language="go" methods="Wrap() ListWithLineBreaks()" expressions="server" />

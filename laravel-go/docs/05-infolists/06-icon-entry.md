---
title: Icon entry
---

## Introduction

An icon entry displays a read-only value as an [icon](../../../ui/docs/10-icons.md). Use `Icon()` to choose an icon for each status:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewIconEntry("status").
	Icon(func(ctx *filament.Context) (string, error) {
		switch ctx.EntryState() {
		case "shipped":
			return filament.HeroiconTruck, nil
		case "delivered":
			return filament.HeroiconCheckBadge, nil
		}

		return filament.HeroiconClock, nil
	})
```

Screen readers use the icon's `Tooltip()` if you set one, otherwise they read “Yes” or “No” for a boolean, the enum label or the value itself.

<DynamicSetting language="go" methods="Icon()" expressions="browser" />

Use `infolists.NewIconEntryFromAttribute(models.OrderStatus)` to build an entry from a [record attribute](../resources/attributes#building-components-from-attributes). An [enum](../resources/enums#displaying-enum-values) can supply the icon and color. Override either with `Icon()` or `Color()`, or use `WithoutIcon()` or `WithoutColor()` to ignore that enum setting.

## Customizing the color

Icons are gray by default. You may change the [color](../schemas/primes#coloring-text) using `Color()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewIconEntry("priority").
	Icon(filament.HeroiconFlag).
	Color(func(ctx *filament.Context) (filament.Color, error) {
		if ctx.EntryState() == "urgent" {
			return filament.ColorDanger, nil
		}

		return filament.ColorInfo, nil
	})
```

<DynamicSetting language="go" methods="Color()" expressions="browser" />

## Customizing the size

The default size is `filament.IconSizeLarge`. You may also use `IconSizeExtraSmall`, `IconSizeSmall`, `IconSizeMedium`, `IconSizeExtraLarge` or `IconSizeTwoExtraLarge`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewIconEntry("priority").
	Icon(filament.HeroiconFlag).
	Size(filament.IconSizeSmall)
```

<DynamicSetting language="go" methods="Size()" expressions="browser" />

## Handling booleans

Use `Boolean(true)` to display a green check for true and a red cross for false:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewIconEntry("is_paid").
	Boolean(true)
```

Filament detects `bool` and `*bool` fields on the current struct. Use `Boolean(false)` to turn this off. For a map subject, call `Boolean(true)` explicitly. To read a struct's value, use a [`State()` callback](overview#reading-a-subject-and-related-data).

An empty value uses the [default or placeholder](overview#setting-defaults-and-placeholders). `false`, `0` and `"0"` display the false icon.

<DynamicSetting language="go" methods="Boolean()" expressions="browser" />

### Customizing the boolean icons and colors

Setting a true or false icon or color enables boolean mode. The entry uses these settings when neither the entry nor its enum supplies an icon or color:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewIconEntry("is_paid").
	TrueIcon(filament.HeroiconCheckBadge).
	TrueColor(filament.ColorSuccess).
	FalseIcon(filament.HeroiconClock).
	FalseColor(filament.ColorWarning)
```

Use `WithoutTrueIcon()` or `WithoutFalseIcon()` to hide that icon.

<DynamicSetting language="go" methods="TrueIcon() FalseIcon() TrueColor() FalseColor()" expressions="browser" />

## Listing multiple values

A slice displays one icon per nonblank item. Icons wrap by default. Use `Wrap(false)` to keep them on one line or `ListWithLineBreaks(true)` to put each on its own line:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewIconEntry("checks").
	State([]bool{true, false, true}).
	Boolean(true).
	Tooltip(func(ctx *filament.Context) (string, error) {
		if ctx.EntryState() == true {
			return "Passed", nil
		}

		return "Failed", nil
	}).
	ListWithLineBreaks(true)
```

For a list, Filament resolves each icon's settings, tooltip and URL on the server with the item as `ctx.EntryState()`. To access a related record with `ctx.Subject()` and its owner with `ctx.ParentSubject()`, put the icon entry inside a [repeatable entry](repeatable-entry).

<DynamicSetting language="go" methods="Wrap() ListWithLineBreaks()" expressions="browser" />

---
title: Prime components
---

## Introduction

Prime components display content in a schema. `schemas.NewText()` shows a paragraph of escaped text:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewText("Choose a page from the navigation to get started.")
```

## Coloring text

You may set a text's semantic color using `Color()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText("Published").
	Color(filament.ColorSuccess)
```

Choose `filament.ColorGray` (the default), `filament.ColorPrimary`, `filament.ColorSuccess`, `filament.ColorInfo`, `filament.ColorWarning`, or `filament.ColorDanger`. Gray keeps the ordinary text color. The other colors use the theme's palettes, with shades for light and dark mode. Color changes presentation only; include meaningful text rather than conveying a status through color alone.

You may also choose a Tailwind CSS 4.1 palette, such as `filament.ColorIndigo` or `filament.ColorEmerald`. Use `filament.ColorGray` to reset the text to its default semantic color.

Invalid color names and unsupported sizes or weights fail rendering with an error that includes the rejected value. This also applies to values returned by callbacks or expressions.

<DynamicSetting language="go" methods="Color()" expressions="browser" />

For example, you may change the color when a field's value changes:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText("Publication status").
	Color(filament.When(filament.State("status").Is("published"), filament.ColorSuccess, filament.ColorWarning))
```

An application that overrides the theme's palettes must preserve readable contrast against its backgrounds.

### Using custom colors

[Define your color in your stylesheet](../../../ui/docs/09-colors.md#defining-stylesheet-values-and-surfaces), then use its name as a `filament.Color` constant. You don't need to register it on the server:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

const ColorBrand filament.Color = "brand"

var plan = schemas.NewText("Enterprise").
	Color(ColorBrand).
	Badge(true)
```

Use the same constant in expressions and callbacks returning `(filament.Color, error)`. The server checks that the resolved name matches `[a-z][a-z0-9-]*`, not that your stylesheet defines it. Check contrast in both modes: Filament preserves exact single or paired colors even when contrast is low.

## Sizing and weighting text

You may set the font size and weight independently:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText("Publication summary").
	Size(filament.TextSizeLarge).
	Weight(filament.FontWeightSemiBold)
```

Sizes are `filament.TextSizeExtraSmall`, `filament.TextSizeSmall`, `filament.TextSizeMedium`, `filament.TextSizeLarge`, and `filament.TextSizeExtraLarge`. Weights are `filament.FontWeightThin`, `filament.FontWeightExtraLight`, `filament.FontWeightLight`, `filament.FontWeightNormal`, `filament.FontWeightMedium`, `filament.FontWeightSemiBold`, `filament.FontWeightBold`, `filament.FontWeightExtraBold`, and `filament.FontWeightBlack`. Without an explicit size or weight, ordinary text uses the theme's body size and normal weight, while badges use its caption size and medium weight.

<DynamicSetting language="go" methods="Size() Weight()" expressions="browser" />

## Changing the font family

Text uses the panel's font by default. You may change it to `filament.FontFamilySans`, `filament.FontFamilySerif` or `filament.FontFamilyMono`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText(`28o.-AK%D~xh*.:[4"3)zPiC`).
	FontFamily(filament.FontFamilyMono)
```

<DynamicSetting language="go" methods="FontFamily()" expressions="browser" />

## Showing text as a badge

You may present text as a noninteractive badge:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText("Published").
	Color(filament.ColorSuccess).
	Badge(true)
```

Badges use the theme's badge typography unless you set `Size()` or `Weight()`. They display escaped text, not interactive controls or live announcements. Do not rely on a badge alone to announce a status change to screen reader users.

The `Badge()` setting defaults to `false`. Pass `false` to return to ordinary text.

<DynamicSetting language="go" methods="Badge()" expressions="browser" />

### Adding an icon to the badge

You may add an [icon](../../../ui/docs/10-icons.md) to the badge. It appears before the text by default, and you may move it after the text using `IconPosition()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText("Warning").
	Color(filament.ColorWarning).
	Badge(true).
	Icon(filament.HeroiconExclamationTriangle).
	IconPosition(filament.IconPositionAfter)
```

The icon uses the badge's color. Its size defaults to `filament.IconSizeSmall`, and you may change it to `filament.IconSizeMedium` or `filament.IconSizeLarge` using `IconSize()`. Text that isn't a badge doesn't show the icon.

<DynamicSetting language="go" methods="Icon() IconPosition() IconSize()" expressions="browser" />

## Adding a tooltip to the text

You may add a tooltip to the text using `Tooltip()`:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewText(`28o.-AK%D~xh*.:[4"3)zPiC`).
	Tooltip("Your secret recovery code")
```

The tooltip appears when the user hovers over or focuses the text. Don't put information only in a tooltip that the user needs to complete a task.

<DynamicSetting language="go" methods="Tooltip()" expressions="browser" />

## Allowing the text to be copied to the clipboard

You may make the text copyable, so clicking it copies the text to the clipboard. Optionally specify a confirmation message and its duration in milliseconds:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText(`28o.-AK%D~xh*.:[4"3)zPiC`).
	FontFamily(filament.FontFamilyMono).
	Copyable(true).
	CopyMessage("Code copied").
	CopyMessageDuration(1500)
```

The message defaults to “Copied” and shows for 2000 milliseconds, and is announced to assistive technology. Copying needs a secure (HTTPS) connection.

<DynamicSetting language="go" methods="Copyable() CopyMessage()" expressions="browser" />

<DynamicSetting language="go" methods="CopyMessageDuration()" expressions="none" />

## Showing an unordered list

Use `schemas.NewUnorderedList()` to show one bullet for each visible item you pass it. Each string becomes a [`schemas.Text`](#introduction) component:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewUnorderedList([]string{"Tables", "Schemas", "Actions", "Notifications"})
```

Pass `schemas.Text` components as the items to format each one. A section or a custom component with its own children still counts as one item:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewUnorderedList([]filament.Component{
	schemas.NewText("Daily backups"),
	schemas.NewText("Priority support").
		Size(filament.TextSizeLarge),
}).
	Size(filament.TextSizeLarge)
```

The list's `Size()` controls the bullets independently of each item's [text size](#sizing-and-weighting-text). It accepts the same sizes and defaults to the theme's body size.

<DynamicSetting language="go" methods="Size()" expressions="browser" />

To change the items with the request, pass a [callback](overview#working-out-components-from-the-forms-state) instead. Give each item a stable [key](overview#setting-component-keys), such as `Key("backups")`, so it keeps its identity when items move. The list shares the surrounding context and adds no form state or persistence of its own.

Fields can be items too. The built-in list renderer doesn't display named slots, but the form can still validate and submit fields in them.

Filament omits the list if it has no items or you hide every item. To avoid empty list items, use [`Hidden()`](overview#hiding-components) on custom components instead of hiding their content in React.

Only include data the user may see. Give custom content meaningful text and accessible names for any controls.

<DynamicSetting language="go" methods="NewUnorderedList()" expressions="none" />

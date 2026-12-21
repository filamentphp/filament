---
title: Prime components
---

## Introduction

Prime components display simple content. Use `schemas.NewText()` for plain, escaped text, [`schemas.NewIcon()`](#showing-an-icon) for a standalone icon and [`schemas.NewUnorderedList()`](#showing-an-unordered-list) for a bulleted list of components:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewText("Choose a page from the navigation to get started.")
```

You may change the text's content using `Content()`, or clear it with `Content("")`.

<DynamicSetting language="go" methods="Content()" expressions="browser" />

## Rendering HTML

Pass a `filament.HTMLString` to `schemas.NewText()` or `Content()` to include links and emphasis:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText(filament.HTMLString(`<strong>Warning:</strong> Read the <a href="/terms">terms</a>.`))
```

The browser sanitizes every `filament.HTMLString`. It keeps `strong`, `b`, `em`, `i`, `br`, `code` and `a` with an HTTP, HTTPS or relative `href`. Only `href` on links survives. Badges and copy buttons keep link text without making it interactive.

Only send content the user may see. Escape interpolated values and check link destinations before including them in HTML:

```go
import (
	"html"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText(func(ctx *filament.Context) (filament.HTMLString, error) {
	return filament.HTMLString("Billing contact: <strong>" + html.EscapeString(ctx.String("name")) + "</strong>"), nil
})
```

Expressions return plain strings. For copying, the server strips tags, skips scripts, styles, templates, `noscript`, SVG and MathML, decodes entities and collapses whitespace, including line breaks, to spaces.

For [custom components](../../../ui/docs/03-custom-components.md#rendering-formatted-content), pass a `filament.HTMLString` directly in your props. It sends both `html` and `plain`. Use `value.Plain()` for the plain text or `string(value)` for the original markup.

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

Choose `filament.ColorGray` (the default), `filament.ColorPrimary`, `filament.ColorSuccess`, `filament.ColorInfo`, `filament.ColorWarning` or `filament.ColorDanger`. Don't convey a status through color alone.

You may also pass a Tailwind CSS 4.1 palette, such as `filament.ColorIndigo`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText("Featured").
	Color(filament.ColorIndigo)
```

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

### Using custom colors

[Define a color in your stylesheet](../../../ui/docs/09-colors.md#defining-stylesheet-values-and-surfaces), then pass its name as a `filament.Color`:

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

Callbacks and expressions may return it too.

A name must start with a lowercase letter and contain only lowercase letters, digits and hyphens. Filament doesn't check that your stylesheet defines it, so check its contrast in light and dark mode.

## Showing text as a badge

You may show text as a badge using `Badge()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText("Published").
	Color(filament.ColorSuccess).
	Badge(true)
```

A badge isn't interactive and doesn't announce changes to screen readers.

<DynamicSetting language="go" methods="Badge()" expressions="browser" />

### Adding an icon to the badge

You may add an [icon](../../../ui/docs/10-icons.md) to the badge using `Icon()`, and move it after the text using `IconPosition()`:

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

The icon is `filament.IconSizeSmall` by default, and you may change it to `filament.IconSizeMedium` or `filament.IconSizeLarge` using `IconSize()`. Text that isn't a badge doesn't show the icon.

<DynamicSetting language="go" methods="Icon() IconPosition() IconSize()" expressions="browser" />

## Sizing and weighting text

You may set the font size and weight using `Size()` and `Weight()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText("Publication summary").
	Size(filament.TextSizeLarge).
	Weight(filament.FontWeightSemiBold)
```

Sizes are `filament.TextSizeExtraSmall`, `filament.TextSizeSmall`, `filament.TextSizeMedium`, `filament.TextSizeLarge` and `filament.TextSizeExtraLarge`. Weights are `filament.FontWeightThin`, `filament.FontWeightExtraLight`, `filament.FontWeightLight`, `filament.FontWeightNormal`, `filament.FontWeightMedium`, `filament.FontWeightSemiBold`, `filament.FontWeightBold`, `filament.FontWeightExtraBold` and `filament.FontWeightBlack`. Text uses the theme's body size and normal weight by default, and badges use its caption size and medium weight.

<DynamicSetting language="go" methods="Size() Weight()" expressions="browser" />

## Changing the font family

You may change the font family to `filament.FontFamilySans`, `filament.FontFamilySerif` or `filament.FontFamilyMono` using `FontFamily()`. Text uses the panel's font by default:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText(`28o.-AK%D~xh*.:[4"3)zPiC`).
	FontFamily(filament.FontFamilyMono)
```

<DynamicSetting language="go" methods="FontFamily()" expressions="browser" />

## Adding a tooltip to the text

You may add a tooltip to the text using `Tooltip()`:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewText(`28o.-AK%D~xh*.:[4"3)zPiC`).
	Tooltip("Your secret recovery code")
```

Don't put information the user needs only in a tooltip.

<DynamicSetting language="go" methods="Tooltip()" expressions="browser" />

## Allowing the text to be copied to the clipboard

Use `Copyable()` to let the user click the text to copy it to the clipboard. You may customize the confirmation message using `CopyMessage()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText(`28o.-AK%D~xh*.:[4"3)zPiC`).
	FontFamily(filament.FontFamilyMono).
	Copyable(true).
	CopyMessage("Code copied")
```

Copying needs a secure (HTTPS) connection.

<DynamicSetting language="go" methods="Copyable() CopyMessage()" expressions="browser" />

## Showing an icon

Pass a Heroicon constant or a registered [icon name or alias](../../../ui/docs/10-icons.md) to `schemas.NewIcon()`. The icon doesn't trigger an action or submit a form value:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewIcon(filament.HeroiconStar)
```

You may replace the icon using `Icon()`. An empty name hides it.

<DynamicSetting language="go" methods="NewIcon() Icon()" expressions="browser" />

### Providing an accessible label

Screen readers ignore decorative icons. If the icon conveys information that isn't available as text, use `aria-label` to name it or `aria-labelledby` to reference existing text:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewIcon(filament.HeroiconCheckCircle).
	ExtraAttributes(map[string]string{"aria-label": "Verified"})
```

### Setting the icon color

Icons use `filament.ColorPrimary` by default. You may set any of the same [colors as text](#coloring-text), including [custom colors](#using-custom-colors):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewIcon(filament.HeroiconExclamationCircle).
	Color(filament.ColorDanger)
```

<DynamicSetting language="go" methods="Color()" expressions="browser" />

### Setting the icon size

Icons use `filament.IconSizeMedium` by default. You may set the size to `filament.IconSizeExtraSmall`, `filament.IconSizeSmall`, `filament.IconSizeLarge`, `filament.IconSizeExtraLarge` or `filament.IconSizeTwoExtraLarge`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewIcon(filament.HeroiconStar).
	Size(filament.IconSizeLarge)
```

<DynamicSetting language="go" methods="Size()" expressions="browser" />

### Adding a tooltip to the icon

`Tooltip()` shows plain text on hover and keyboard focus. It also names the icon for screen readers unless you provide an accessible label:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewIcon(filament.HeroiconClock).
	Tooltip("Awaiting review")
```

<DynamicSetting language="go" methods="Tooltip()" expressions="browser" />

## Showing an unordered list

You may show a bulleted list using `schemas.NewUnorderedList()`. Each string becomes a [`schemas.Text`](#introduction) component:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewUnorderedList([]string{"Tables", "Schemas", "Actions", "Notifications"})
```

You may pass a `[]filament.HTMLString` for [formatted text](#rendering-html). To mix text with other components, use `schemas.NewText()` for each text item:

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

The list's `Size()` sets the bullets' size, separately from each item's [text size](#sizing-and-weighting-text).

<DynamicSetting language="go" methods="Size()" expressions="browser" />

You may return the same slices from a [callback](overview#working-out-components-from-the-forms-state):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewUnorderedList(func(ctx *filament.Context) ([]string, error) {
	items := []string{"Daily backups"}
	if ctx.String("plan") == "pro" {
		items = append(items, "Priority support")
	}

	return items, nil
})
```

If items move, return components with stable [keys](overview#setting-component-keys), such as `schemas.NewText("Daily backups").Key("backups")`, so they keep their identity.

Fields may be items too. The list doesn't display named slots, but fields inside them still validate and submit.

The list isn't shown when every item is hidden. To hide a custom component's item, use [`Hidden()`](overview#hiding-components) rather than rendering nothing in React. Only include data the user may see.

<DynamicSetting language="go" methods="NewUnorderedList()" expressions="none" />

## Showing an image

You may display an image using `schemas.NewImage()`. Describe its content in the required alternative text, or pass an empty string for a decorative image:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewImage("/images/team.png", "Team at the launch")
```

You may replace the source using `URL()` and the alternative text using `Alt()`. Only use image URLs from sources you trust.

Only provide URLs the current user may access; hiding an image or knowing its URL never grants permission to read a private file, so its serving endpoint must enforce authorization. The browser accepts relative, HTTP(S), `blob:` and `data:image/` URLs, and does not render other URL schemes.

Decorative images have no accessible name or tooltip and do not enter the keyboard tab order.

<DynamicSetting language="go" methods="NewImage() URL() Alt()" expressions="browser" />

### Sizing an image

Images are `8rem` tall by default, with an automatic width. You may change either dimension using `ImageWidth()` and `ImageHeight()`, passing integer pixels or a CSS string:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewImage("/images/team.png", "Team at the launch").
	ImageWidth(240).
	ImageHeight("auto")
```

Use `ImageSize()` to set both dimensions. `WithoutImageWidth()` restores the automatic width, and `WithoutImageHeight()` restores the default height of `8rem`. A callback restores them by returning `"auto"` for the width or `"8rem"` for the height. A callback that needs both pixels and CSS lengths returns strings, such as `"64px"`.

The image keeps its natural proportions inside its box. Set the height to `"auto"` when the width should determine its proportional height.

<DynamicSetting language="go" methods="ImageWidth() ImageHeight() ImageSize()" expressions="browser" />

### Aligning an image

Images align to the start by default. You may use `AlignCenter()`, `AlignEnd()`, `AlignLeft()` or `AlignRight()`, and restore the default using `AlignStart()`:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewImage("/images/team.png", "Team at the launch").
	AlignCenter()
```

You may also pass a `filament.Alignment` to `Alignment()`.

Images follow the text direction: left aligns like start, and right like end.

<DynamicSetting language="go" methods="Alignment()" expressions="browser" />

### Adding a tooltip to an image

Use `Tooltip()` for additional information on hover and keyboard focus. The tooltip describes the image without replacing its alt text; an identical tooltip is omitted to avoid repeating its name. `WithoutTooltip()` clears it:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewImage("/images/office.jpg", "Our London office").
	Tooltip("Open Monday to Friday")
```

<DynamicSetting language="go" methods="Tooltip()" expressions="browser" />

### Displaying an avatar

Use `Circular()` with equal dimensions for a circular avatar. Circular images crop to fill their box; pass `false` to restore the ordinary image:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewImage("/images/ada.jpg", "Ada Lovelace").
	ImageSize(64).
	Circular(true)
```

<DynamicSetting language="go" methods="Circular()" expressions="browser" />

### Adding image attributes

Use `ExtraAttributes()` for classes and safe HTML attributes, including `srcset` and `sizes` for responsive images. Image settings control the source, dimensions and accessible name; event handlers and attributes that override those settings are ignored:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewImage("/images/office.jpg", "Our London office").
	ExtraAttributes(map[string]string{"loading": "lazy", "data-office": "london"})
```

Custom components may send the same [`ImageProps`](../../../ui/docs/03-custom-components.md#reusing-standalone-images) and use the exported React `Image` component.

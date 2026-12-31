---
title: Text column
---

## Introduction

Text columns display simple text:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("title")
```

Formatting changes only what the cell displays. Sorting, searching and filtering still use the stored value.

Callbacks read the original value with `ctx.ColumnState()` and the row with `ctx.ColumnRecord()`. On a resource table, the row holds the table's columns and anything you load with [`Requires()`](overview#loading-attributes-for-a-calculation).

## Customizing the color

You may set a color for the text:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("status").
	Color(filament.ColorPrimary)
```

Choose `filament.ColorGray` (the default), `filament.ColorPrimary`, `filament.ColorSuccess`, `filament.ColorInfo`, `filament.ColorWarning`, `filament.ColorDanger` or a Tailwind CSS palette such as `filament.ColorIndigo`.

## Adding an icon

Text columns may also have an icon:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("email").
	Icon(filament.HeroiconOutlinedEnvelope)
```

The icon appears before the text by default. You may move it after the text using `IconPosition()`, and give it its own color using `IconColor()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("email").
	Icon(filament.HeroiconOutlinedEnvelope).
	IconPosition(filament.IconPositionAfter).
	IconColor(filament.ColorPrimary)
```

<DynamicSetting language="go" methods="Color() Icon() IconPosition() IconColor()" expressions="server" />

## Displaying as a "badge"

You may display the text as a badge using the `Badge()` method. Combine it with a [color](#customizing-the-color) that matches each status:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("status").
	Badge(true).
	Color(func(ctx *filament.Context) (filament.Color, error) {
		switch ctx.ColumnState() {
		case "reviewing":
			return filament.ColorWarning, nil
		case "published":
			return filament.ColorSuccess, nil
		case "rejected":
			return filament.ColorDanger, nil
		default:
			return filament.ColorGray, nil
		}
	})
```

<DynamicSetting language="go" methods="Badge()" expressions="server" />

An [enum](../resources/enums#displaying-enum-values) supplies its own label, color and icon unless you override them. Use `WithoutColor()` or `WithoutIcon()` to hide the enum's color or icon.

## Formatting

Use `FormatStateUsing()` to change the displayed text. The callback receives the state and returns the text:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("status").
	FormatStateUsing(func(ctx *filament.Context, state any) (any, error) {
		return strings.ToUpper(state.(string)), nil
	})
```

Other callbacks, such as `Color()` and `Tooltip()`, still receive the original state. Each column has one format, so `FormatStateUsing()`, the date methods, `Numeric()` and `Money()` replace each other. Use `WithoutFormatStateUsing()` to remove the format.

<DynamicSetting language="go" methods="FormatStateUsing()" expressions="none" />

By default, `time.Time` values display using `time.DateTime` (`2006-01-02 15:04:05`).

### Date formatting

You may use the `Date()`, `DateTime()` and `Time()` methods to format the column's state. They read a `time.Time`, text in the `2006-01-02 15:04:05`, date-only or RFC 3339 layouts, or a Unix timestamp. Set a custom Go layout with `DateFormat()`, `DateTimeFormat()` or `TimeFormat()`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("created_at").
	DateTime().
	DateTimeFormat("2 January 2006 15:04")
```

Dates use Laravel's locale for the current request, as described for [text entries](../infolists/text-entry#localizing-dates-and-times).

#### Relative date formatting

You may use `Since()` to format the state relative to now, such as "3 days ago":

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("created_at").
	Since()
```

#### Displaying a formatted date in a tooltip

You may use `DateTooltip()`, `DateTimeTooltip()`, `TimeTooltip()` or `SinceTooltip()` to show a formatted date in a tooltip:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("created_at").
	Since().
	DateTimeTooltip()
```

Use `DateTooltipFormat()`, `DateTimeTooltipFormat()` or `TimeTooltipFormat()` to set the tooltip's layout. These methods replace any [`Tooltip()`](#adding-a-tooltip).

#### Setting the timezone for date formatting

Use `Timezone()` to set an IANA time zone for the column's dates and date tooltips:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("created_at").
	DateTime().
	Timezone("America/New_York")
```

Without one, dates display in UTC.

### Number formatting

The `Numeric()` method formats a column as a number with commas between thousands:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("stock").
	Numeric().
	NumericDecimalPlaces(0)
```

You may also use `NumericLocale()`, or set `NumericDecimalSeparator()` and `NumericThousandsSeparator()` yourself, as for [text entries](../infolists/text-entry#number-formatting).

### Money formatting

The `Money()` method formats a number as an amount of an ISO 4217 currency. Use `MoneyDivideBy()` to convert stored minor units, such as cents:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("price").
	Money("EUR").
	MoneyDivideBy(100)
```

### Rendering Markdown

The `Markdown()` method renders the state as Markdown:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("description").
	Markdown(true)
```

### Rendering HTML

The `HTML()` method renders the state as HTML:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("description").
	HTML(true)
```

The browser renders Markdown and HTML and sanitizes the result with DOMPurify, removing scripts and event handlers. Install the `marked` and `dompurify` packages described in the [installation guide](../introduction/installation#installing-the-frontend).

<DynamicSetting language="go" methods="Markdown() HTML()" expressions="none" />

#### Returning HTML from a formatter

Strings display literally by default. To mark an individual result as HTML, return a `filament.HTMLString` from `FormatStateUsing()`:

```go
import (
	"fmt"
	"html"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("reference").
	FormatStateUsing(func(ctx *filament.Context, state any) (any, error) {
		return filament.HTMLString("<strong>" + html.EscapeString(fmt.Sprint(state)) + "</strong>"), nil
	})
```

Escape interpolated values, and use ordinary strings for user content.

## Displaying a description

Descriptions display smaller text below the value:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("title").
	Requires("subtitle").
	Description(func(ctx *filament.Context) (string, error) {
		subtitle := ctx.ColumnRecord().Attributes["subtitle"]
		if subtitle == nil {
			return "", nil
		}

		return fmt.Sprint(subtitle), nil
	})
```

Use `DescriptionAbove()` to display a description above the value. A column may have one description above and one below:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("title").
	DescriptionAbove("Internal").
	Description("Reviewed")
```

A later call replaces the description in the same position, and empty text removes it.

<DynamicSetting language="go" methods="Description() DescriptionAbove()" expressions="none" />

## Setting a default value

Use `Default()` to display a value when the record's value is `nil`, blank text or an empty list:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("status").
	Default("draft")
```

<DynamicSetting language="go" methods="Default()" expressions="none" />

## Displaying a placeholder

Use `Placeholder()` to display muted text in an empty cell, without treating it as the value:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("notes").
	Placeholder("No notes")
```

<DynamicSetting language="go" methods="Placeholder()" expressions="server" />

## Listing multiple values

A text column displays a list as comma-separated values. You may use `ListWithLineBreaks()` to put each value on its own line, or `Bulleted()` to add a bullet point to each one:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("authors").
	ListWithLineBreaks(true)
```

Callbacks such as `Color()`, `Icon()` and `Tooltip()` run once for each value. `Badge()` receives the whole list.

<DynamicSetting language="go" methods="ListWithLineBreaks() Bulleted()" expressions="server" />

### Limiting the number of values in the list

You can limit the number of values in the list using `LimitList()`. The cell shows how many items it left out:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("authors").
	ListWithLineBreaks(true).
	LimitList(3)
```

#### Expanding the limited list

You can let users expand and collapse the limited items using `ExpandableLimitedList()`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("authors").
	ListWithLineBreaks(true).
	LimitList(3).
	ExpandableLimitedList(true)
```

Users can expand the list only when `ListWithLineBreaks()` or `Bulleted()` puts each item on its own line.

### Splitting a single value into multiple list items

You may split a text value into list items using `Separator()`. This is useful for displaying comma-separated tags [as badges](#displaying-as-a-badge):

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("tags").
	Badge(true).
	Separator(",")
```

<DynamicSetting language="go" methods="LimitList() ExpandableLimitedList() Separator()" expressions="none" />

## Customizing the text size

Text columns use the body text size by default. You may change it to `filament.TextSizeExtraSmall`, `filament.TextSizeSmall`, `filament.TextSizeMedium`, `filament.TextSizeLarge` or `filament.TextSizeExtraLarge`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("title").
	Size(filament.TextSizeLarge)
```

## Customizing the font weight

Text columns have regular font weight by default. You may change it to `filament.FontWeightThin`, `filament.FontWeightExtraLight`, `filament.FontWeightLight`, `filament.FontWeightNormal`, `filament.FontWeightMedium`, `filament.FontWeightSemiBold`, `filament.FontWeightBold`, `filament.FontWeightExtraBold` or `filament.FontWeightBlack`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("title").
	Weight(filament.FontWeightBold)
```

## Customizing the font family

Text columns use the panel's font by default. You may change it to `filament.FontFamilySans`, `filament.FontFamilySerif` or `filament.FontFamilyMono`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("sku").
	FontFamily(filament.FontFamilyMono)
```

<DynamicSetting language="go" methods="Size() Weight() FontFamily()" expressions="server" />

## Handling long text

### Limiting text length

You may `Limit()` the length of the column's value. Truncated text ends with `...`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("description").
	Limit(50)
```

You may use `LimitEnd()` to append any other string, or an empty one to append nothing:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("description").
	Limit(50).
	LimitEnd(" (more)")
```

### Limiting word count

You may limit the number of `Words()` displayed in the column:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("description").
	Words(10)
```

`WordsEnd()` sets its end text in the same way. A limit of `0` removes it. Neither limit applies to Markdown or HTML.

The cell sends only the shortened text. If the user may see the full value, show it in a [tooltip](#adding-a-tooltip) and let them [copy it](#allowing-the-text-to-be-copied-to-the-clipboard):

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

var fullText = func(ctx *filament.Context) (string, error) {
	return fmt.Sprint(ctx.ColumnState()), nil
}

var _ = tables.NewTextColumn("description").
	Words(10).
	Tooltip(fullText).
	Copyable(true).
	CopyableState(fullText)
```

<DynamicSetting language="go" methods="Limit() LimitEnd() Words() WordsEnd()" expressions="none" />

### Allowing text wrapping

Text columns don't wrap by default. Use `Wrap()` to let the text continue on the next line:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("description").
	Wrap(true)
```

<DynamicSetting language="go" methods="Wrap()" expressions="server" />

#### Limiting text to a specific number of lines

You may clamp wrapped text to a number of lines using `LineClamp()`. Clamping only changes what is visible. The browser still receives and copies the full text:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("description").
	Wrap(true).
	LineClamp(2)
```

<DynamicSetting language="go" methods="LineClamp()" expressions="none" />

## Adding a prefix or suffix

You may add text before or after the value using `Prefix()` and `Suffix()`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("domain").
	Prefix("https://").
	Suffix(".com")
```

<DynamicSetting language="go" methods="Prefix() Suffix()" expressions="none" />

## Adding a tooltip

Use `Tooltip()` to show text on hover and keyboard focus:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("status").
	Tooltip("Updated nightly")
```

<DynamicSetting language="go" methods="Tooltip()" expressions="server" />

## Allowing the text to be copied to the clipboard

Use `Copyable()` to let the user click the text to copy it to the clipboard. You may customize the confirmation message using `CopyMessage()`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTextColumn("email").
	Copyable(true).
	CopyMessage("Email address copied")
```

Copying doesn't open the record. By default, it uses the displayed plain text, including the prefix and suffix. `CopyableState()` overrides it. Copying needs a secure (HTTPS) connection.

<DynamicSetting language="go" methods="Copyable() CopyMessage()" expressions="server" />

<DynamicSetting language="go" methods="CopyableState()" expressions="none" />

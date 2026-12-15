---
title: Text entry
---

## Introduction

Text entries display simple text:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("title")
```

## Customizing the color

You may set a color for the text:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("status").
	Color(filament.ColorPrimary)
```

Choose `filament.ColorGray` (the default), `filament.ColorPrimary`, `filament.ColorSuccess`, `filament.ColorInfo`, `filament.ColorWarning`, `filament.ColorDanger` or a Tailwind CSS palette such as `filament.ColorIndigo`.

<DynamicSetting language="go" methods="Color()" expressions="browser" />

## Adding an icon

Text entries may also have an icon:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("email").
	Icon(filament.HeroiconOutlinedEnvelope)
```

The icon appears before the text by default. You may move it after the text using `IconPosition()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("email").
	Icon(filament.HeroiconOutlinedEnvelope).
	IconPosition(filament.IconPositionAfter)
```

The icon color defaults to the text color, but you may customize it separately using `IconColor()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("email").
	Icon(filament.HeroiconOutlinedEnvelope).
	IconColor(filament.ColorPrimary)
```

<DynamicSetting language="go" methods="Icon() IconPosition() IconColor()" expressions="browser" />

## Displaying as a "badge"

You may display the text as a badge using `Badge(true)`. Combine it with a [color](#customizing-the-color) that matches each status:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("status").
	Badge(true).
	Color(func(ctx *filament.Context) (filament.Color, error) {
		switch ctx.EntryState() {
		case "reviewing":
			return filament.ColorWarning, nil
		case "published":
			return filament.ColorSuccess, nil
		case "rejected":
			return filament.ColorDanger, nil
		}

		return filament.ColorGray, nil
	})
```

You may add other things to the badge, like an [icon](#adding-an-icon).

<DynamicSetting language="go" methods="Badge()" expressions="browser" />

## Formatting

Use `FormatStateUsing()` to change the displayed text without changing the entry's state. The callback receives the state and returns the text:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("status").
	FormatStateUsing(func(ctx *filament.Context, state any) (string, error) {
		return fmt.Sprintf("Status: %v", state), nil
	})
```

Other callbacks, such as `Color()` and `Tooltip()`, still receive the original state from `ctx.EntryState()`. Formatting runs on the server, so a formatted entry doesn't follow a [browser expression](overview#showing-entries-alongside-fields). Each format method replaces any earlier one, and `FormatStateUsing(nil)` removes it.

<DynamicSetting language="go" methods="FormatStateUsing()" expressions="none" />

### Date formatting

You may use the `Date()`, `DateTime()` and `Time()` methods to format the entry's state. They read a `time.Time`, text in the `2006-01-02 15:04:05`, date-only or RFC 3339 layouts, or a Unix timestamp. Other values display unchanged:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("created_at").
	DateTime()
```

They default to the `Jan 2, 2006`, `Jan 2, 2006 15:04:05` and `15:04:05` formats. You may set a custom [Go layout](https://pkg.go.dev/time#pkg-constants) with `DateFormat()`, `DateTimeFormat()` or `TimeFormat()`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("created_at").
	DateTime().
	DateTimeFormat("Jan 2, 2006 15:04")
```

Dates display in English. There are no locale-dependent formats.

#### Relative date formatting

You may use `Since()` to format the state relative to now in English, such as “2 days ago”:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("created_at").
	Since()
```

#### Displaying a formatted date in a tooltip

You may use `DateTooltip()`, `DateTimeTooltip()`, `TimeTooltip()` or `SinceTooltip()` to show a formatted date in a tooltip, often to give more detail:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("created_at").
	Since().
	DateTimeTooltip()
```

Use `DateTooltipFormat()`, `DateTimeTooltipFormat()` or `TimeTooltipFormat()` to set the tooltip's format. These methods replace any [`Tooltip()`](overview#presenting-the-value).

#### Setting the timezone for date formatting

Use `Timezone()` to set an IANA time zone for the entry's dates and date tooltips:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("created_at").
	DateTime().
	Timezone("America/New_York")
```

Without one, dates display in UTC. Text without an offset is read as UTC.

<DynamicSetting language="go" methods="Timezone() DateFormat() DateTimeFormat() TimeFormat() DateTooltipFormat() DateTimeTooltipFormat() TimeTooltipFormat()" expressions="none" />

### Number formatting

The `Numeric()` method formats an entry as a number:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("stock").
	Numeric()
```

It reads numbers and numeric text, formats them in English with commas between thousands and shows up to three decimal places. Other values display unchanged. You may customize the number of decimal places with `NumericDecimalPlaces()`, or use `NumericMaxDecimalPlaces()` to round to at most that many without trailing zeros:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("stock").
	Numeric().
	NumericDecimalPlaces(0)
```

Number formatting is always English. You may set `NumericDecimalSeparator()` and `NumericThousandsSeparator()` yourself, and an empty thousands separator removes it:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("stock").
	Numeric().
	NumericDecimalPlaces(2).
	NumericDecimalSeparator(",").
	NumericThousandsSeparator(".")
```

<DynamicSetting language="go" methods="NumericDecimalPlaces() NumericMaxDecimalPlaces() NumericDecimalSeparator() NumericThousandsSeparator()" expressions="none" />

### Money formatting

The `Money()` method formats a number as an amount of an ISO 4217 currency:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("price").
	Money("EUR")
```

Use `MoneyDivideBy()` to convert stored minor units, such as cents:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("price").
	Money("EUR").
	MoneyDivideBy(100)
```

An empty currency uses USD. Amounts are formatted in English, with each currency's own number of decimal places unless you set `MoneyDecimalPlaces()`. Values that aren't numeric display unchanged.

<DynamicSetting language="go" methods="Money() MoneyDivideBy() MoneyDecimalPlaces()" expressions="none" />

### Rendering Markdown

`Markdown(true)` renders the state as Markdown:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("description").
	Markdown(true)
```

### Rendering HTML

`HTML(true)` renders the state as HTML:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("description").
	HTML(true)
```

<DynamicSetting language="go" methods="Markdown() HTML()" expressions="none" />

The browser renders Markdown and HTML and sanitizes the result with DOMPurify, removing scripts and event handlers. Install the `marked` and `dompurify` packages described in the [installation guide](../introduction/installation#installing-the-frontend).

Use `Prose(true)` to give the rendered content typographic styles for headings, paragraphs and lists. Markdown has them by default.

<DynamicSetting language="go" methods="Prose()" expressions="browser" />

## Listing multiple values

A text entry displays a slice or array as comma-separated values. You may use `ListWithLineBreaks(true)` to put each value on its own line:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("authors").
	ListWithLineBreaks(true)
```

Each item must be text, a finite number, a boolean, a `time.Time` or `nil`, and blank items are left out. A map still fails rendering, so select a value or list from it. Callbacks such as `Color()`, `Icon()`, `URL()` and `Tooltip()` run once for each value, and `ctx.EntryState()` returns that value.

### Adding bullet points to the list

You may add a bullet point to each list item using `Bulleted(true)`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("authors").
	Bulleted(true)
```

<DynamicSetting language="go" methods="ListWithLineBreaks() Bulleted()" expressions="browser" />

### Limiting the number of values in the list

You can limit the number of values in the list using `LimitList()`. Zero removes the limit:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("authors").
	ListWithLineBreaks(true).
	LimitList(3)
```

#### Expanding the limited list

You can let users expand and collapse the limited items using `ExpandableLimitedList(true)`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("authors").
	ListWithLineBreaks(true).
	LimitList(3).
	ExpandableLimitedList(true)
```

Users can expand the list only when `ListWithLineBreaks()` or `Bulleted()` puts each item on its own line. If an expression controls either setting, Filament sends all items for the expandable list even when it starts inline.

### Splitting a single value into multiple list items

You may split a text value into list items using `Separator()`. This is useful for displaying comma-separated tags [as badges](#displaying-as-a-badge):

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("tags").
	Badge(true).
	Separator(",")
```

An empty separator removes it.

<DynamicSetting language="go" methods="LimitList() ExpandableLimitedList() Separator()" expressions="none" />

## Customizing the text size

Text entries use the body text size by default. You may change it to `filament.TextSizeExtraSmall`, `filament.TextSizeSmall`, `filament.TextSizeMedium`, `filament.TextSizeLarge` or `filament.TextSizeExtraLarge`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("title").
	Size(filament.TextSizeLarge)
```

## Customizing the font weight

Text entries have regular font weight by default. You may change it to `filament.FontWeightThin`, `filament.FontWeightExtraLight`, `filament.FontWeightLight`, `filament.FontWeightNormal`, `filament.FontWeightMedium`, `filament.FontWeightSemiBold`, `filament.FontWeightBold`, `filament.FontWeightExtraBold` or `filament.FontWeightBlack`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("title").
	Weight(filament.FontWeightBold)
```

## Customizing the font family

Text entries use the panel's font by default. You may change it to `filament.FontFamilySans`, `filament.FontFamilySerif` or `filament.FontFamilyMono`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("api_key").
	Label("API key").
	FontFamily(filament.FontFamilyMono)
```

<DynamicSetting language="go" methods="Size() Weight() FontFamily()" expressions="browser" />

## Handling long text

### Limiting text length

You may `Limit()` the length of the entry's value. Truncated text ends with `...`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("description").
	Limit(50)
```

You may use `LimitEnd()` to append any other string, or an empty one to append nothing:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("description").
	Limit(50).
	LimitEnd(" (more)")
```

### Limiting word count

You may limit the number of `Words()` displayed in the entry:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("description").
	Words(10)
```

`WordsEnd()` sets its end text in the same way. Zero removes either limit, and neither applies to Markdown or HTML.

<DynamicSetting language="go" methods="Limit() LimitEnd() Words() WordsEnd()" expressions="none" />

### Limiting text to a specific number of lines

You may clamp the text to a number of lines using `LineClamp()`. Zero removes the clamp:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("description").
	LineClamp(2)
```

### Preventing text wrapping

Text wraps to the next line by default. You can prevent this using `Wrap(false)`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("description").
	Wrap(false)
```

<DynamicSetting language="go" methods="LineClamp()" expressions="none" />

<DynamicSetting language="go" methods="Wrap()" expressions="browser" />

## Adding a prefix or suffix

You may add text before or after the value using `Prefix()` and `Suffix()`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("domain").
	Prefix("https://").
	Suffix(".com")
```

<DynamicSetting language="go" methods="Prefix() Suffix()" expressions="none" />

## Allowing the text to be copied to the clipboard

You may make the text copyable, so clicking it copies the text to the clipboard. Optionally specify a confirmation message and its duration in milliseconds:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("api_key").
	Label("API key").
	Copyable(true).
	CopyMessage("API key copied").
	CopyMessageDuration(1500)
```

`CopyableState()` copies a different value from the one displayed. Copying needs a secure (HTTPS) connection, and an entry with a [URL](overview#presenting-the-value) opens the link instead.

<DynamicSetting language="go" methods="Copyable() CopyMessage()" expressions="browser" />

<DynamicSetting language="go" methods="CopyableState() CopyMessageDuration()" expressions="none" />

## Adding suffix and prefix actions

Prefix and suffix actions default to small icon buttons. Give each action an icon or choose another trigger.

You may place an [action](../actions/overview) before or after the entry using `PrefixAction()` or `SuffixAction()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("cost").
	Prefix("€").
	SuffixAction(actions.NewAction("copyCostToPrice").Icon(filament.HeroiconDocumentDuplicate))
```

Use `PrefixActions()` and `SuffixActions()` to add several. Each call appends actions in the order you register them.

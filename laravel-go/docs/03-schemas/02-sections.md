---
title: Sections
---

## Introduction

You may want to separate your fields into sections, each with a heading and description. To do this, you can use a section component:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Rate limiting").
	Description("Prevent abuse by limiting the number of requests per period").
	Schema([]filament.Component{
		forms.NewTextInput("requests_per_minute").Numeric(),
	})
```

<DynamicSetting language="go" methods="Heading() Description()" expressions="browser" />

You can also use a section without a header, which just wraps the components in a simple card. Pass an empty heading, as in `schemas.NewSection("")`, and leave out the description:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("").
	Schema([]filament.Component{
		forms.NewTextInput("site_name"),
	})
```

## Adding an icon to the section's header

You may add an icon to the section's header using the `Icon()` method. `IconColor()` changes its color, and `IconSize()` accepts `filament.IconSizeSmall`, `filament.IconSizeMedium` or `filament.IconSizeLarge` (the default):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Cart").
	Description("The items you have selected for purchase").
	Icon(filament.HeroiconShoppingBag).
	IconColor(filament.ColorPrimary).
	IconSize(filament.IconSizeMedium).
	Schema([]filament.Component{
		schemas.NewText("Your cart is empty."),
	})
```

<DynamicSetting language="go" methods="Icon() IconColor() IconSize()" expressions="browser" />

Pass an empty value, such as `""`, to clear these settings.

## Setting the heading level

Sections use an `h2` heading by default. You may choose `schemas.HeadingLevelH1` through `schemas.HeadingLevelH6` to match the page's document outline:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewSection("Billing").
	HeadingLevel(schemas.HeadingLevelH3)
```

<DynamicSetting language="go" methods="HeadingLevel()" expressions="browser" />

## Positioning the heading and description aside

You may use `Aside()` to align the heading and description on the left, and the components inside a card on the right. They stack when the section is narrower than `64rem`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Rate limiting").
	Description("Prevent abuse by limiting the number of requests per period").
	Aside(true).
	Schema([]filament.Component{
		forms.NewTextInput("requests_per_minute").Numeric(),
	})
```

<DynamicSetting language="go" methods="Aside()" expressions="browser" />

### Positioning the content before the heading

Use `ContentBefore()` with `Aside()` to position the content before the heading and description on wide sections:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Rate limiting").
	Aside(true).
	ContentBefore(true).
	Schema([]filament.Component{
		forms.NewTextInput("requests_per_minute").Numeric(),
	})
```

<DynamicSetting language="go" methods="ContentBefore()" expressions="browser" />

## Collapsing sections

Sections may be `Collapsible()` to optionally hide long content:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Cart").
	Description("The items you have selected for purchase").
	Schema([]filament.Component{
		forms.NewTextInput("coupon_code"),
	}).
	Collapsible(true)
```

Your sections may be `Collapsed()` by default, which also makes them collapsible unless you set `Collapsible()` yourself:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Cart").
	Description("The items you have selected for purchase").
	Schema([]filament.Component{
		forms.NewTextInput("coupon_code"),
	}).
	Collapsed(true)
```

<DynamicSetting language="go" methods="Collapsible() Collapsed()" expressions="browser" />

Aside sections don't collapse. Collapsing only hides content. Its fields still fill, validate and submit, so protect sensitive data with authorization instead.

### Persisting collapsed sections in the user's browser

You can remember whether the user collapsed a section in local storage using the `PersistCollapsed()` method, so it stays that way when they reload the page. The section needs a `Key()`, which identifies it within the panel and page:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Cart").
	Key("cart").
	Schema([]filament.Component{
		forms.NewTextInput("coupon_code"),
	}).
	Collapsible(true).
	PersistCollapsed(true)
```

<DynamicSetting language="go" methods="PersistCollapsed()" expressions="browser" />

Inside a repeater, the key includes the item's key, so only persist a choice per item when item keys stay with their records.

## Compact section styling

When nesting sections, you can use a more compact styling:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Rate limiting").
	Description("Prevent abuse by limiting the number of requests per period").
	Schema([]filament.Component{
		forms.NewTextInput("requests_per_minute").Numeric(),
	}).
	Compact(true)
```

<DynamicSetting language="go" methods="Compact()" expressions="browser" />

## Secondary section styling

By default, sections have a contrasting background color, which makes them stand out against a gray background. Secondary styling gives the section a less contrasting background, which suits a section nested inside another section:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Notes").
	Schema([]filament.Component{
		forms.NewTextInput("notes"),
	}).
	Secondary(true).
	Compact(true)
```

<DynamicSetting language="go" methods="Secondary()" expressions="browser" />

## Removing the section's container

You may remove the section's card using `Contained(false)`. Use `Divided()` to draw a line between the components inside the section:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Contact details").
	Contained(false).
	Divided(true).
	Schema([]filament.Component{
		forms.NewTextInput("email").Email(),
		forms.NewTextInput("phone").Tel(),
	})
```

<DynamicSetting language="go" methods="Contained() Divided()" expressions="browser" />

## Inserting actions and other components in the header of a section

You may insert [actions](../06-actions/01-overview.md) and any other schema component (usually [prime components](03-primes.md)) into the header of a section by passing them to the `AfterHeader()` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Rate limiting").
	Description("Prevent abuse by limiting the number of requests per period").
	AfterHeader([]filament.Component{
		actions.NewAction("test"),
	}).
	Schema([]filament.Component{
		schemas.NewText("Requests are limited per API key."),
	})
```

## Inserting actions and other components in the footer of a section

You may insert actions and any other schema component into the footer of a section by passing them to the `Footer()` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Rate limiting").
	Description("Prevent abuse by limiting the number of requests per period").
	Schema([]filament.Component{
		schemas.NewText("Requests are limited per API key."),
	}).
	Footer([]filament.Component{
		actions.NewAction("test"),
	})
```

## Inserting components above and below the section

`AboveContent()` and `BelowContent()` insert components above and below the section:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Billing").
	AboveContent([]filament.Component{
		schemas.NewText("Invoices are sent on the first of the month."),
	}).
	Schema([]filament.Component{
		forms.NewTextInput("billing_email").Email(),
	}).
	BelowContent([]filament.Component{
		schemas.NewText("Prices exclude tax."),
	})
```

## Adding a label above the section

You may add a label above the section with `Label()`, and insert components before and after it with `BeforeLabel()` and `AfterLabel()`, which only appear with a label:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("").
	Label("Shipping address").
	AfterLabel([]filament.Component{
		schemas.NewText("Optional").Badge(true),
	}).
	Schema([]filament.Component{
		forms.NewTextInput("street"),
	})
```

<DynamicSetting language="go" methods="Label()" expressions="browser" />

Each of these positions accepts components, a `*filament.Schema` or a callback returning either. Calling the method again replaces that position. Each position has a remover named after it, such as `WithoutAfterLabel()`, which removes it. The position's name adds a level to the keys and state paths of its fields, so a field named `note` in `AfterHeader()` has the state path `afterHeader.note`. Give sections distinct keys when they share a parent.

## Using grid columns within a section

You may use the `Columns()` method to create a [grid](01-overview.md) within the section:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Address").
	Schema([]filament.Component{
		forms.NewTextInput("city"),
		forms.NewTextInput("postcode"),
	}).
	Columns(2)
```

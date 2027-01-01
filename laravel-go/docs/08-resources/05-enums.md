---
title: Enums
---

## Defining an enum

You can define an order status's label, color, icon and description on a named type with constants. Implement only the interfaces you need:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type ShippingStatus string

const (
	AwaitingPickup ShippingStatus = "awaiting_pickup"
	Shipped        ShippingStatus = "sent"
)

var (
	_ filament.HasLabel       = Shipped
	_ filament.HasColor       = Shipped
	_ filament.HasIcon        = Shipped
	_ filament.HasDescription = Shipped
)

func (s ShippingStatus) Label() string {
	if s == Shipped {
		return "Shipped"
	}

	return ""
}

func (s ShippingStatus) Color() filament.Color {
	if s == Shipped {
		return filament.ColorSuccess
	}

	return ""
}

func (s ShippingStatus) Icon() string {
	if s == Shipped {
		return filament.HeroiconTruck
	}

	return ""
}

func (s ShippingStatus) Description() string {
	if s == Shipped {
		return "On its way to the customer."
	}

	return "Ready for the carrier to collect."
}

func (ShippingStatus) Options() []forms.SelectOption {
	return forms.SelectOptions(AwaitingPickup, Shipped)
}
```

Go doesn't retain constant names at runtime. Without a label, Filament turns the stored key into readable text, so `AwaitingPickup` displays as “Awaiting pickup” with the default color and no icon.

For translations, implement `LabelContext(ctx context.Context) string` or `DescriptionContext(ctx context.Context) string` and use `lang.Get(ctx, ...)`. Filament prefers these methods to `Label()` and `Description()` and calls them in the current request's locale.

## Displaying enum values

Give your `Order` model a `Status ShippingStatus` field. To show the same green “Shipped” badge with a truck icon on the detail page, include the typed value under `status` in the [schema's map subject](../infolists/overview). For a struct subject, use a `State()` callback that returns `order.Status`.

```go
import (
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("status").
	Badge(true)

infolists.NewTextEntry("status").
	Badge(true)
```

Both components also use the enum's label, color and icon without `Badge(true)` and for each value in a list. Sorting, searching and filtering still use the stored value, `sent`.

To show just the icon, use [`tables.NewIconColumn("status")`](../tables/icon-column) or [`infolists.NewIconEntry("status")`](../infolists/icon-entry). When a text or icon entry previews an enum from a form, use `Live(true)` on the field so the server can format the new value.

Use `Color()` or `Icon()` to override the enum on one component, or `WithoutColor()` or `WithoutIcon()` to suppress it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("status").
	Color(filament.ColorGray).
	WithoutIcon()
```

<DynamicSetting language="go" methods="Badge() Color() Icon()" expressions="server" />

`FormatStateUsing()` receives the original value. Use it to replace the label without changing the color or icon. Color and icon callbacks can read the original item with `ctx.ColumnState()` or `ctx.EntryState()`.

## Using an enum for options

Call `Options(forms.SelectOptions(AwaitingPickup, Shipped))` on a [radio](../forms/radio), [select](../forms/select) or [select filter](../tables/filters) to show the labels and descriptions, or on [toggle buttons](../forms/toggle-buttons) to show the labels, colors and icons. The form submits the chosen constant and the filter matches its stored value.

Fixed options and options returned by a callback keep their typed keys. `When()` and `Switch()` option expressions use string keys, including on submission.

When you build these components [from an attribute](attributes#building-components-from-attributes), the `Options()` method on `ShippingStatus` supplies the choices. Use a form subject or table model with a `Status ShippingStatus` field:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type OrderAttribute string

const OrderStatus OrderAttribute = "status"

var _ filament.HasAttribute = OrderStatus

func (a OrderAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a))
}

forms.NewRadioFromAttribute(OrderStatus)

forms.NewToggleButtonsFromAttribute(OrderStatus)

forms.NewSelectFromAttribute(OrderStatus)

filters.NewSelectFilterFromAttribute(OrderStatus)
```

For custom records that contain stored keys instead of typed values, set `Options(forms.SelectOptions(AwaitingPickup, Shipped))` on the attribute. Use `tables.NewTextColumnFromAttribute(OrderStatus)` and `infolists.NewTextEntryFromAttribute(OrderStatus)` to display them.

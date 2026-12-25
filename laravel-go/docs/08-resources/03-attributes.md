---
title: Record attributes
---

## Defining attributes

You can describe the fields of a model, settings struct or data object with typed string constants. Define an `Attribute()` method on the string type and list the fields in a slice:

```go
package models

import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

type OrderAttribute string

const (
	OrderTotal   OrderAttribute = "total"
	OrderStatus  OrderAttribute = "status"
	OrderNotes   OrderAttribute = "notes"
	OrderCountry OrderAttribute = "country"
	OrderCity    OrderAttribute = "city"
)

var OrderAttributes = []OrderAttribute{OrderTotal, OrderStatus, OrderNotes, OrderCountry, OrderCity}

func (a OrderAttribute) Attribute() *filament.Attribute {
	switch a {
	case OrderTotal:
		return filament.NewAttribute(string(a)).
			Label("Order total").
			Rules([]validation.Rule{rule.Required, rule.Numeric}).
			AuthorizeUpdate(func(*filament.Context) error {
				return auth.Deny("Change the line items instead.")
			}).
			Sortable(true).
			Description("Amount in cents")
	case OrderStatus:
		return filament.NewAttribute(string(a)).
			Options([][2]string{{"pending", "Pending"}, {"paid", "Paid"}})
	case OrderNotes:
		return filament.NewAttribute(string(a)).
			Label("Delivery notes").
			Rules([]validation.Rule{rule.Max(500)})
	case OrderCity:
		return filament.NewAttribute(string(a)).
			DependsOn(OrderCountry).
			Searchable(true)
	}

	return filament.NewAttribute(string(a))
}
```

Each `Rules()` call adds rules. `AuthorizeView()` and `AuthorizeUpdate()` declare independent access decisions that allow access by default.

**Your application must enforce these decisions, including on components built from attributes.** When you register an attribute on a [resource](overview), `Readable()` and `Sortable()` still control access to the column and sorting.

<DynamicSetting language="go" methods="Label() Options()" expressions="server" />

<DynamicSetting language="go" methods="Rules() Description()" expressions="none" />

`Sortable()` and `Searchable()` also accept `func(ctx context.Context) (bool, error)`.

## Inferring field types and options

`Type(record)` and `IsNullable(record)` find the field by its snake case name or `db` tag. Go can't list constants at runtime, so give the field type an `Options()` method to supply its choices to `GetOptions(ctx, record)`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

type PaymentStatus string

const (
	Pending PaymentStatus = "pending"
	Paid    PaymentStatus = "paid"
)

func (PaymentStatus) Options() []forms.SelectOption {
	return []forms.SelectOption{
		forms.NewSelectOption(Pending, "Awaiting payment"),
		forms.NewSelectOption(Paid, "Paid"),
	}
}
```

Use `Options()` to override inferred choices or `WithoutOptions()` to restore inference.

## Building components from attributes

Pass a case to a `…FromAttribute()` constructor to build a field, table column, infolist entry, text filter or select filter with the case's name and the attribute's settings:

```go
import (
	"app/models"

	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/tables"
)

var input = forms.NewTextInputFromAttribute(models.OrderTotal)

var notes = forms.NewTextareaFromAttribute(models.OrderNotes).
	Autosize(true)

var column = tables.NewTextColumnFromAttribute(models.OrderTotal)

var entry = infolists.NewTextEntryFromAttribute(models.OrderTotal)

var filter = filters.NewSelectFilterFromAttribute(models.OrderStatus)
```

Fields get the attribute's label and rules, and selects and radios get the options you set with `Options()`. Callbacks run for each request, as they do when you pass them to the component yourself.

Columns and entries get the attribute's label, and columns get its `Sortable()` setting, including a callback.

Text filters get only the case's name, and select filters also get its options when they're a fixed list. Options callbacks and expressions aren't copied, so call `Options()` on the filter instead.

A [named condition](../tables/filters) isn't one attribute, so `NewFilter()` has no `…FromAttribute()` constructor. `NewTextInput()` and the other constructors that take a name never read an attribute, even one with the same name.

### Overriding an attribute for one component

Methods you call after a `…FromAttribute()` constructor replace the attribute's setting for that component only. `Rules()` and rule methods such as `MaxValue()` add to the attribute's rules:

```go
import (
	"app/models"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
)

var refund = actions.NewAction("refund").
	Schema([]filament.Component{
		forms.NewTextInputFromAttribute(models.OrderTotal).
			Label("Refund amount").
			Numeric().
			MaxValue(100),
	})

var amount = tables.NewTextColumnFromAttribute(models.OrderTotal).
	Label("Amount")
```

### Finding the attribute a component was built from

`AttributeCase()` returns the case passed to a `…FromAttribute()` constructor, or nil for a component built with a name:

```go
import (
	"app/models"

	"github.com/filamentphp/filament-laravel-go/forms"
)

var attributeCase = forms.NewTextInputFromAttribute(models.OrderTotal).
	AttributeCase() // models.OrderTotal
```

---
title: Record attributes
---

## Defining attributes

You can describe the fields of a model, settings struct or data object with typed string constants. These examples assume `models.Order` has `ID`, `Total`, `Status`, `Country`, `City` and `Reference` fields.

Define an `Attribute()` method on the string type and list the fields in a slice:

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

var _ filament.HasAttribute = OrderTotal

var OrderAttributes = []filament.HasAttribute{OrderTotal, OrderStatus, OrderNotes, OrderCountry, OrderCity}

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

Each `Rules()` call adds rules. [`AuthorizeView()` and `AuthorizeUpdate()`](#restricting-access-to-an-attribute) decide who may see and change the field.

Pass `models.OrderAttributes` to the resource's [`Attributes()`](api#enabling-the-api) to use all the cases. To mix individual cases with manual attributes or restrict a case on one resource, use `NewAttributeFromAttribute()`:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
)

filament.NewResource[models.Order]().
	Attributes([]filament.ResourceAttribute{
		filament.NewAttributeFromAttribute(models.OrderTotal).
			Readable(false),
		filament.NewAttribute("reference"),
	})
```

Calling `AuthorizeView()` on `NewAttributeFromAttribute()` adds a restriction for that resource. It can't grant access the case denies.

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

Fields get the attribute's label and rules, and selects, radios, checkbox lists and toggle buttons get the options you set with `Options()`. Without them, selects, radios, checkbox lists and toggle buttons use the options of the field's type on the form's subject, such as a type with an `Options()` method. Callbacks run for each request, as they do when you pass them to the component yourself.

Columns and entries get the attribute's label, and columns get its `Sortable()` setting, including a callback. Text columns and entries use [enum options](enums) to display stored keys with their labels, colors and icons. [Select columns](../tables/select-column) also use the attribute's options, reading the fields in `DependsOn()` from each record.

Text, select and [ternary](../tables/ternary-filters) filters get the case's name and fixed text label. Select filters also get its fixed options or, when none are set, the model field type's `Options()`. Options callbacks and expressions aren't copied, so call `Options()` on the filter instead.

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

## Restricting access to an attribute

Use `AuthorizeView()` and `AuthorizeUpdate()` to decide who may see and change an attribute. Each takes a callback that returns `nil` to allow access or a denial such as `auth.Deny()`, and allows access by default. For example, only finance staff may change an order's total, and nobody may change it after a refund:

```go
package models

import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
)

type User struct {
	ID              int64
	CanViewOrders   bool
	CanChangeTotals bool
}

type Order struct {
	ID             int64
	Total          int64
	RefundedAmount int64
}

var total = filament.NewAttribute("total").
	AuthorizeView(func(ctx *filament.Context) error {
		user := auth.User[User](ctx)

		return auth.Allow(user != nil && user.CanViewOrders)
	}).
	AuthorizeUpdate(func(ctx *filament.Context) error {
		order, err := ctx.Subject[Order]()
		if err != nil {
			return err
		}
		if user := auth.User[User](ctx); user == nil || !user.CanChangeTotals || order != nil && order.RefundedAmount > 0 {
			return auth.Deny("Only finance staff can change totals.")
		}

		return nil
	})
```

The callback may read the current user with `auth.User()`, the record with `ctx.Subject[Order]()` and the panel with `ctx.PanelID()`. Filament also runs it without a record, such as for a new record, sorting a list or describing the API, so `Subject()` may return nil. Outside a panel request, `PanelID()` returns `""`, and a job that checks access itself must first attach the user with `auth.WithUser()`. Any error other than a denial fails the request.

Components built with a `…FromAttribute()` constructor apply these decisions. A component built with a name ignores them. Calling `Hidden(false)` or `Disabled(false)` on a component doesn't lift them.

Use [resource authorization](overview#authorizing-resource-access) to restrict operations across interfaces. The resource's [`Readable()`](overview#restricting-attributes) rules restrict reads only. [API writes](api#restricting-writable-attributes) check update access without a record on create and against the current record on update.

A field the caller may not view isn't sent to the browser. A field they may not update is disabled, and a request that changes it anyway fails with the denial's message as the field's error. An entry the caller may not view isn't sent either.

A table column leaves out the value of each record the caller may not view. When the decision denies access without a record, the table leaves out the column and its sorting, and lists leave out filters built from the attribute.

A [checkbox column](../tables/checkbox-column) or [select column](../tables/select-column) also checks update access before enabling its control and again before saving. With `Records()`, its view and update checks can read the row with `ctx.Subject[filament.Record]()`. Read-only columns check access without a record for this source.

The [resource API](api) checks each declared case without a record before offering search, sorting and filtering or describing it in OpenAPI. It checks the decision again for each record before returning its value. [Data sources](data-sources) also check the cases they return for each record.

### Checking access yourself

Check the decision before you read or write the value somewhere else, such as in an import. `ViewAuthorization()` and `UpdateAuthorization()` take the context and the record, or nil without one:

```go
import (
	"context"

	"app/models"

	"go.laravel.com/model"
)

func importTotal(ctx context.Context, order *models.Order, total int64) error {
	if err := models.OrderTotal.Attribute().UpdateAuthorization(ctx, order); err != nil {
		return err
	}
	order.Total = total

	return model.Save(ctx, order)
}
```

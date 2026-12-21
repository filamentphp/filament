---
title: Record attributes
---

## Defining attributes

You can describe the fields of a model, settings struct or data object with typed string constants. Define an `Attribute()` method on the string type and list the fields in a slice:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

type OrderAttribute string

const (
	OrderTotal   OrderAttribute = "total"
	OrderCountry OrderAttribute = "country"
	OrderCity    OrderAttribute = "city"
)

var OrderAttributes = []OrderAttribute{OrderTotal, OrderCountry, OrderCity}

func (a OrderAttribute) Attribute() *filament.Attribute {
	switch a {
	case OrderTotal:
		return filament.NewAttribute(string(a)).
			Label("Order total").
			Rules([]validation.Rule{rule.Required, rule.Numeric, rule.Min(0)}).
			AuthorizeUpdate(func(*filament.Context) error {
				return auth.Deny("Change the line items instead.")
			}).
			Sortable(true).
			Description("Amount in cents")
	case OrderCity:
		return filament.NewAttribute(string(a)).
			DependsOn(OrderCountry).
			Searchable(true)
	}

	return filament.NewAttribute(string(a))
}
```

Each `Rules()` call adds rules. `AuthorizeView()` and `AuthorizeUpdate()` declare independent access decisions that allow access by default.

**Your application must enforce these decisions and validate input.** Defining attributes doesn't configure components. When you register an attribute on a [resource](overview), `Readable()` and `Sortable()` still control access to the column and sorting.

<DynamicSetting language="go" methods="Label() Options()" expressions="server" />

<DynamicSetting language="go" methods="Rules() Description()" expressions="none" />

`Sortable()` and `Searchable()` also accept `func(ctx context.Context) (bool, error)`.

## Inferring field types and options

`Type(record)` and `IsNullable(record)` find the field by its snake case name or `db` tag. Go can't list constants at runtime, so give the field type an `Options()` method to supply its choices to `GetOptions(ctx, record)`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

type OrderStatus string

const (
	Pending OrderStatus = "pending"
	Paid    OrderStatus = "paid"
)

func (OrderStatus) Options() []forms.SelectOption {
	return []forms.SelectOption{
		forms.NewSelectOption(Pending, "Awaiting payment"),
		forms.NewSelectOption(Paid, "Paid"),
	}
}
```

Use `Options()` to override inferred choices or `WithoutOptions()` to restore inference.

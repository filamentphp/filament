---
title: Proposals
---

## Storing suggested changes

Call `Proposals()` on a [shared action](overview#sharing-an-action-across-interfaces) to let people suggest new values for someone else to review and apply. Suggesting stores the changes without running the action or changing the record.

Call `Proposals()` before `Handler()`. `Handler()` copies the action, so a later call doesn't reach the registered action.

Pass the [attribute](../resources/attributes) constants people may suggest to `proposals.New()`. The action's `Schema()` must hold one field for each of them and nothing else.

```go
import (
	"context"
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/proposals"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

type Product struct {
	ID        int64
	ManagerID int64
	Price     float64
	Stock     int64
}

type ProductAttribute string

const (
	ProductPrice ProductAttribute = "price"
	ProductStock ProductAttribute = "stock"
)

func (a ProductAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a))
}

type CorrectionInput struct {
	Price string `json:"price"`
	Stock string `json:"stock"`
}

func correctProduct(ctx context.Context, product *Product, input CorrectionInput) (*Product, error) {
	if err := auth.Allow(auth.User[models.User](ctx).ID == product.ManagerID); err != nil {
		return nil, err
	}
	price, err := strconv.ParseFloat(input.Price, 64)
	if err != nil {
		return nil, err
	}
	stock, err := strconv.ParseInt(input.Stock, 10, 64)
	if err != nil {
		return nil, err
	}
	product.Price, product.Stock = price, stock

	return product, model.Save(ctx, product)
}

var correct = actions.NewAction("correct").
	Schema([]filament.Component{
		forms.NewTextInput("price").
			Required(true).
			Prefix("£"),
		forms.NewTextInput("stock").
			Required(true),
	}).
	Proposals(proposals.New(ProductPrice, ProductStock).
		AuthorizeUsing(func(_ *filament.Context, user *models.User, operation proposals.Operation, product *Product) error {
			switch operation {
			case proposals.Suggest, proposals.View:
				return nil
			case proposals.Dismiss, proposals.Apply:
				return auth.Allow(user.ID == product.ManagerID)
			}

			return auth.Allow(false)
		})).
	Handler(correctProduct)

var products = filament.NewResource[Product]().
	Actions(correct)
```

Add this migration to your application's `database/migrations` list and run it with `go run . migrate` on each database that holds records with proposals:

```go
import (
	"github.com/filamentphp/filament-laravel-go/proposals"
	"go.laravel.com/db"
)

db.Migration{Name: "2026_12_23_000000_create_filament_proposals", Run: proposals.CreateTable}
```

Proposals are stored on the context's connection, beside the record, and follow it across pages in the same panel, tenant and resource. Keep the model's type, connection name, database name and table stable.

## Authorizing proposals

`AuthorizeUsing()` is required: registering the action panics without it. Filament calls it with the signed-in `user`, the `operation` and the record: `proposals.Suggest`, `proposals.View`, `proposals.Dismiss` or `proposals.Apply`. Return a `*auth.Denial` to deny the operation.

Filament also checks the resource's `AuthorizeResourceUsing()` and `AuthorizeRecordUsing()` access for every operation. Suggesting doesn't require permission to run the action. Applying runs the action's handler, so it still [authorizes the write](overview#sharing-an-action-across-interfaces).

Suggesting and applying also require permission to view every attribute passed to `proposals.New()`. Other viewers see only the suggested values of attributes whose `AuthorizeView()` allows them.

You can't combine proposals with `RequiresReadIdentifier()`.

## Suggesting changes

Use `Suggest()` on a copy from `actions.Lookup()` to place a **Suggest changes** button in a schema whose [subject](../forms/subjects) is the record. It opens a form with the proposal attributes' fields and saved values, and stores only the values the user changed. If someone saves the record while the form is open, Filament asks the user to choose a value before it stores the suggestion, so a suggestion never reverts their save. The copy's key is the action's name followed by `Suggestion`, such as `correctSuggestion`, so the action and its copy can share a schema.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func productDetails(products filament.ResourceReader, product *filament.Subject) (*schemas.Section, error) {
	correct, err := actions.Lookup(products, "correct")
	if err != nil {
		return nil, err
	}

	return schemas.NewSection("Product").
		Subject(product).
		Schema([]filament.Component{
			correct.Suggest(),
		}), nil
}
```

After the suggestion is stored, Filament reloads the page. Use `SuccessRedirectURL()` on the copy to go elsewhere.

## Reviewing proposals

Add `proposals.ForRecord()` to a [timeline](../schemas/timeline) whose subject is the record. Each entry shows who suggested the change, the saved value and the suggested value. When the saved value changed after the suggestion, the entry marks it.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/proposals"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

type Product struct {
	ID        int64
	ManagerID int64
	Price     float64
	Stock     int64
}

func productTimeline(products *filament.Resource[Product]) *schemas.Timeline {
	return schemas.NewTimeline().
		Sources([]filament.TimelineSource{
			proposals.ForRecord(products),
		})
}
```

**Review and apply** opens the action's form with the suggested values. Other fields show their latest saved values. If someone saved a different value for a suggested field since the suggestion was made, Filament asks the reviewer to choose a value, as in [resolving concurrent edits](../forms/persistence#resolving-concurrent-edits).

Applying runs the action as the reviewer, with the reviewed values, and then reloads the page. **Dismiss** asks for confirmation, then closes the suggestion without changing the record. Each suggestion can be applied or dismissed once.

[Record history](../schemas/record-history) shows an applied suggestion as a change with the source `proposal`, requested by the person who suggested it and performed by the reviewer.

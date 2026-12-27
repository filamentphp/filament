package admin

import (
	"context"
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

type ProductAttribute string

const (
	ProductPrice ProductAttribute = "price"
	ProductStock ProductAttribute = "stock"
)

func (a ProductAttribute) Attribute() *filament.Attribute {
	if a == ProductStock {
		return filament.NewAttribute(string(a)).Label("In stock")
	}

	return filament.NewAttribute(string(a))
}

type productCorrection struct {
	Price string `json:"price"`
	Stock int64  `json:"stock"`
}

func correctProduct(ctx context.Context, product *models.Product, input productCorrection) (*models.Product, error) {
	if err := auth.Allow(models.CurrentUser(ctx).ManagesPrices); err != nil {
		return nil, err
	}
	price, err := strconv.ParseFloat(input.Price, 64)
	if err != nil {
		return nil, err
	}
	product.Price, product.Stock = price, input.Stock

	return product, model.Save(ctx, product)
}

func products() *filament.Resource[models.Product] {
	manager := func(ctx context.Context, _ *models.Product, _ actions.ApprovalTarget) error {
		return auth.Allow(models.CurrentUser(ctx).ManagesPrices)
	}
	correct := actions.NewAction("correct").
		Label("Correct product details").
		Schema([]filament.Component{
			forms.NewTextInputFromAttribute(ProductPrice).
				Label("Price (£)").
				Required(true).
				Numeric().
				MinValue(0.01),
			forms.NewTextInputFromAttribute(ProductStock).
				Required(true).
				Integer().
				MinValue(0),
		}).
		RequiresApproval(actions.NewApproval().
			AppliedByReviewer(true).
			AuthorizeRequestUsing(func(ctx context.Context, _ *models.Product, _ actions.ApprovalTarget) error {
				return auth.Allow(!models.CurrentUser(ctx).ManagesPrices)
			}).
			AuthorizeViewUsing(func(context.Context, *models.Product, actions.ApprovalTarget) error { return nil }).
			AuthorizeDecisionUsing(manager).
			AuthorizeDirectRunUsing(manager)).
		Handler(correctProduct)

	return filament.NewResource[models.Product]().
		Attributes([]filament.ResourceAttribute{ProductPrice.Attribute(), ProductStock.Attribute()}).
		Actions(correct)
}

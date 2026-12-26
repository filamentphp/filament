package admin

import (
	"context"
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/proposals"
	"go.laravel.com/auth"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"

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
	Stock string `json:"stock"`
}

func correctProduct(ctx context.Context, product *models.Product, input productCorrection) (*models.Product, error) {
	if err := auth.Allow(models.CurrentUser(ctx).ManagesPrices); err != nil {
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

func products() *filament.Resource[models.Product] {
	correct := actions.NewAction("correct").
		Schema([]filament.Component{
			forms.NewTextInput("price").
				Required(true).
				Rules([]validation.Rule{rule.Numeric, rule.Min(0.01)}).
				Prefix("£"),
			forms.NewTextInput("stock").
				Label("In stock").
				Required(true).
				Rules([]validation.Rule{rule.Integer, rule.Min(0)}),
		}).
		Proposals(proposals.New(ProductPrice, ProductStock).
			AuthorizeUsing(func(_ *filament.Context, user *models.User, operation proposals.Operation, _ *models.Product) error {
				switch operation {
				case proposals.Suggest, proposals.View:
					return nil
				case proposals.Dismiss, proposals.Apply:
					return auth.Allow(user.ManagesPrices)
				}

				return auth.Allow(false)
			})).
		Handler(correctProduct)

	return filament.NewResource[models.Product]().Actions(correct)
}

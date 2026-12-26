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
	correct := actions.NewAction("correct").
		Schema([]filament.Component{
			forms.NewTextInputFromAttribute(ProductPrice).
				Required(true).
				Numeric().
				MinValue(0.01).
				Prefix("£"),
			forms.NewTextInputFromAttribute(ProductStock).
				Required(true).
				Integer().
				MinValue(0),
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

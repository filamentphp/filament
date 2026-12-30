package admin

import (
	"context"
	"fmt"
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/exports"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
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

type ProductExporter struct{}

var _ exports.Exporter = ProductExporter{}

func (ProductExporter) Columns() []*exports.ExportColumn {
	return []*exports.ExportColumn{
		exports.NewExportColumn("name").Label("Product"),
		exports.NewExportColumnFromAttribute(ProductPrice).Label("Price (£)").
			FormatStateUsing(func(_ *filament.Context, state any) (string, error) {
				return strconv.FormatFloat(state.(float64), 'f', 2, 64), nil
			}),
		exports.NewExportColumnFromAttribute(ProductStock),
	}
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
		GloballySearchable(true).
		RecordTitleAttribute("name").
		GloballySearchableAttributes("name").
		GlobalSearchResultDetails([][2]string{{"In stock", "stock"}}).
		GlobalSearchResultURL(func(_ context.Context, record *filament.Record) (string, error) {
			return fmt.Sprint("/admin/products?product=", record.Key), nil
		}).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), ProductPrice.Attribute(), ProductStock.Attribute()}).
		Table(tables.NewTable().Columns(
			tables.NewTextColumn("name").Sortable(true),
			tables.NewTextColumnFromAttribute(ProductPrice).FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
				return "£" + strconv.FormatFloat(state.(float64), 'f', 2, 64), nil
			}),
			tables.NewTextColumnFromAttribute(ProductStock),
		).Filters([]filament.ListFilter{
			filters.NewFilter("available").Label("In stock").Query[models.Product](func(_ context.Context, query *model.Builder[models.Product]) *model.Builder[models.Product] {
				return query.Where("stock", ">", 0)
			}),
		})).
		Actions(actions.NewExportAction().Exporter(ProductExporter{}), actions.NewExportBulkAction().Exporter(ProductExporter{}), correct)
}

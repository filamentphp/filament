package admin

import (
	"context"
	"fmt"
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/exports"
	"github.com/filamentphp/filament-laravel-go/actions/imports"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/lang"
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

type ProductImporter struct{}

var _ imports.Importer[models.Product] = ProductImporter{}

func (ProductImporter) Model() models.Product { return models.Product{} }

func (ProductImporter) Columns() []*imports.ImportColumn {
	return []*imports.ImportColumn{
		imports.NewImportColumn("name").
			Guesses([]string{"Product"}).
			RequiredMapping(true).
			Rules([]validation.Rule{rule.Required, rule.Max(255)}).
			Example("Desk lamp"),
		imports.NewImportColumnFromAttribute(ProductPrice).
			Guesses([]string{"Price (£)"}).
			RequiredMapping(true).
			Numeric(true).
			NumericDecimalPlaces(2).
			Rules([]validation.Rule{rule.Required, rule.Numeric, rule.Min(0.01)}).
			Example("29.95"),
		imports.NewImportColumnFromAttribute(ProductStock).
			RequiredMapping(true).
			Integer(true).
			Rules([]validation.Rule{rule.Required, rule.Integer, rule.Min(0)}).
			Example(12),
	}
}

func (ProductImporter) ResolveRecord(ctx *filament.Context, query *model.Builder[models.Product]) (imports.Resolution[models.Product], error) {
	name := ctx.ImportData()["name"]
	if name == nil {
		return imports.Create[models.Product](), nil
	}
	product, err := query.WhereEq("name", name).First(ctx)
	if db.IsNotFound(err) {
		return imports.Create[models.Product](), nil
	}

	return imports.Update(product), err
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
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), ProductPrice.Attribute(), ProductStock.Attribute(), filament.NewAttribute("published_at"), filament.NewAttribute("is_featured")}).
		Table(tables.NewTable().Columns(
			tables.NewTextColumn("name").Sortable(true).Weight(filament.FontWeightMedium),
			tables.NewTextColumnFromAttribute(ProductPrice).Money("GBP"),
			tables.NewTextColumnFromAttribute(ProductStock).Numeric(),
			tables.NewTextColumn("published_at").Label("Publishing date").FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
				switch published := state.(type) {
				case date.Date:
					return published.Format("Jan 2, 2006"), nil
				case *date.Date:
					if published != nil {
						return published.Format("Jan 2, 2006"), nil
					}
				}

				return state, nil
			}),
			tables.NewTextColumn("is_featured").Label("Featured").FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
				if featured, ok := state.(*bool); ok && featured != nil {
					state = *featured
				}
				switch state {
				case true:
					return "Yes", nil
				case false:
					return "No", nil
				}

				return state, nil
			}),
		).Filters([]filament.ListFilter{
			filters.NewFilter("available").Label("In stock").Query[models.Product](func(_ context.Context, query *model.Builder[models.Product]) *model.Builder[models.Product] {
				return query.Where("stock", ">", 0)
			}),
			filters.NewTernaryFilter("is_featured").Label(func(ctx context.Context) (string, error) { return lang.Get(ctx, "Featured"), nil }),
			filters.NewTernaryFilter("published").Attribute("published_at").Nullable().
				Label(func(ctx context.Context) (string, error) { return lang.Get(ctx, "Published"), nil }),
			filters.NewQueryBuilder().Constraints(
				filters.NewTextConstraint("name"),
				filters.NewNumberConstraintFromAttribute(ProductPrice),
				filters.NewNumberConstraintFromAttribute(ProductStock).Integer(true),
				filters.NewDateConstraint("published_at").Label("Publishing date").Nullable(true),
				filters.NewBooleanConstraint("is_featured").Label("Featured").Nullable(true),
			),
		})).
		Actions(
			actions.NewImportAction().Importer(ProductImporter{}).AuthorizeUsing(func(ctx *filament.Context) error {
				return auth.Allow(models.CurrentUser(ctx).ManagesPrices)
			}),
			actions.NewExportAction().Exporter(ProductExporter{}),
			actions.NewExportBulkAction().Exporter(ProductExporter{}),
			correct,
		)
}

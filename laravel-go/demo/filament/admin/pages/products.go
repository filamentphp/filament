package pages

import (
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"

	"app/models"
)

func Products(products *filament.Resource[models.Product]) *filament.Page {
	correct, err := actions.Lookup(products, "correct")
	if err != nil {
		panic(err)
	}
	importProducts, err := actions.Lookup(products, "import")
	if err != nil {
		panic(err)
	}
	export, err := actions.Lookup(products, "export")
	if err != nil {
		panic(err)
	}
	exportSelected, err := actions.Lookup(products, "exportSelected")
	if err != nil {
		panic(err)
	}
	product := filament.NewSubject[models.Product]().ResolveUsing(func(ctx *filament.Context) (*models.Product, error) {
		query, err := ctx.NewQuery[models.Product]()
		if err != nil {
			return nil, err
		}
		if params := ctx.Request().URL.Query(); params.Has("product") {
			record, err := query.Find(ctx, params.Get("product"))

			return &record, err
		}
		record, err := query.WhereEq("name", "Oak desk lamp").First(ctx)

		return &record, err
	})

	return filament.NewPage("products").Content([]filament.Component{
		schemas.NewGrid().
			Columns(filament.Columns{"md": 3}).
			Schema([]filament.Component{
				schemas.NewStat("Total products", func(ctx *filament.Context) (int, error) {
					query, err := ctx.PageTableQuery[models.Product]()
					if err != nil {
						return 0, err
					}

					return query.Count(ctx)
				}),
				schemas.NewStat("Units in stock", func(ctx *filament.Context) (int, error) {
					query, err := ctx.PageTableQuery[models.Product]()
					if err != nil {
						return 0, err
					}

					return query.Sum[int](ctx, "stock")
				}),
				schemas.NewStat("Average price", func(ctx *filament.Context) (*float64, error) {
					query, err := ctx.PageTableQuery[models.Product]()
					if err != nil {
						return nil, err
					}

					return query.Avg[*float64](ctx, "price")
				}).
					Money("GBP"),
			}),
		products.GetTable().
			Heading("Product inventory").
			Description("Review prices and stock levels.").
			HeaderActions(importProducts, export).
			ToolbarActions(
				exportSelected,
				actions.NewDeleteBulkAction().
					AuthorizeIndividualRecords(func(_ *filament.Context, record *models.Product) error {
						return auth.Allow(record.Stock == 0)
					}),
			),
		schemas.NewSection(func(ctx *filament.Context) (string, error) {
			record, err := ctx.Subject[models.Product]()
			if err != nil || record == nil {
				return "", err
			}

			return record.Name, nil
		}).Key("product").Subject(product).
			Description("Staff can request corrections. Price managers can review requests or make corrections directly.").
			Schema([]filament.Component{
				infolists.NewTextEntry("price").Prefix("£").State(productState(func(product *models.Product) any {
					return strconv.FormatFloat(product.Price, 'f', 2, 64)
				})),
				infolists.NewTextEntry("stock").Label("In stock").State(productState(func(product *models.Product) any {
					return product.Stock
				})),
				correct,
				schemas.NewTimeline().Sources([]filament.TimelineSource{actions.ApprovalsForRecord(products)}),
			}),
	})
}

func productState(read func(*models.Product) any) func(*filament.Context) (any, error) {
	return func(ctx *filament.Context) (any, error) {
		product, err := ctx.Subject[models.Product]()
		if err != nil || product == nil {
			return nil, err
		}

		return read(product), nil
	}
}

package billing

import (
	"fmt"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/number"
)

func invoices() *filament.Resource[Invoice] {
	resource := filament.NewResource[Invoice]()
	resource.
		Form(filament.NewSchema(
			forms.NewTextInput("customer").Required(true).MaxLength(255),
			NewAmountInput("amount").Required(true).Currency(currency),
		)).
		Table(tables.NewTable().
			Columns(
				tables.NewTextColumn("customer").Sortable(true),
				tables.NewTextColumn("amount").
					FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
						amount, ok := state.(int64)
						if !ok {
							return nil, fmt.Errorf("billing: got an amount of type %T, want int64", state)
						}

						return number.Format(float64(amount)/100, 2), nil
					}),
				tables.NewTextColumn("currency"),
			).
			DefaultSort("customer")).
		Actions(actions.NewCreateAction().
			Icon(filament.HeroiconPlus).
			CreateAnother(false).
			MutateDataUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
				code, err := currency(ctx)
				if err != nil {
					return nil, err
				}

				// The amount has at most two decimal places, which become
				// minor units.
				text, _ := data["amount"].(string)
				units, cents, _ := strings.Cut(text, ".")
				amount, err := strconv.ParseInt(units+(cents + "00")[:2], 10, 64)
				if err != nil {
					return nil, err
				}

				data["amount"], data["currency"] = amount, code

				return data, nil
			}).
			SuccessRedirectURL(func(ctx *filament.Context) (string, error) {
				return resource.URL().Absolute(false).Build(ctx)
			}))

	create, err := actions.Lookup(resource, "create")
	if err != nil {
		panic(fmt.Errorf("billing: %w", err))
	}

	return resource.Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/").HeaderActions(create),
	})
}

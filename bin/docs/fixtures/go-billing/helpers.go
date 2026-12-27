// The declarations that examples in package billing use without declaring.
package billing

import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
)

type Invoice struct {
	ID       int64
	Customer string
	Amount   int64
	Currency string
}

func Invoices() *filament.Resource[Invoice] {
	return filament.NewResource[Invoice]()
}

func Revenue() *filament.Page {
	return filament.NewPage("revenue")
}

type AmountInput struct {
	filament.FieldBase[*AmountInput]
}

var _ filament.Field = (*AmountInput)(nil)

func NewAmountInput(name string) *AmountInput {
	field := &AmountInput{}
	field.FieldBase = filament.NewFieldBase(field, "acme-amount-input", name)

	return field
}

func (a *AmountInput) Currency[V string | func(ctx *filament.Context) (string, error)](V) *AmountInput {
	return a
}

func (a *AmountInput) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func createInvoicesTable(context.Context) error {
	return nil
}

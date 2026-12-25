package billing

import (
	"regexp"

	"github.com/filamentphp/filament-laravel-go"
)

// AmountInput is an amount of money as decimal text, such as 12.50, shown
// with its currency. Its React component is ui/amount-input.tsx.
type AmountInput struct {
	filament.FieldBase[*AmountInput]

	currency filament.Prop[string]
}

// A method with the wrong signature would make AmountInput a plain
// component, so the compiler checks it's a field.
var _ filament.Field = (*AmountInput)(nil)

var amountPattern = regexp.MustCompile(`^\d{1,9}(\.\d{1,2})?$`)

// NewAmountInput returns an amount in US dollars for the form value name.
func NewAmountInput(name string) *AmountInput {
	field := &AmountInput{currency: filament.NewProp[string]("USD")}
	field.FieldBase = filament.NewFieldBase(field, "acme-amount-input", name)

	return field
}

// Currency sets the currency shown before the amount: a code such as GBP, or
// a callback that works it out from ctx each time the form renders.
func (a *AmountInput) Currency[V string | func(ctx *filament.Context) (string, error)](currency V) *AmountInput {
	a.currency = filament.NewProp[string](currency)

	return a
}

// Props returns the currency.
func (a *AmountInput) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{"currency": a.currency}, nil
}

// ValidateState checks the value is text with up to 9 digits and 2 decimal
// places.
func (a *AmountInput) ValidateState(_ *filament.Context, value any, field filament.ResolvedField) (string, error) {
	text, ok := value.(string)
	if !ok && value != nil {
		return field.ValidationMessage("string", "The :attribute field must be a string."), nil
	}

	if text == "" {
		return field.RequiredError(nil), nil
	}

	if !amountPattern.MatchString(text) {
		return field.ValidationMessage("regex", "The :attribute field format is invalid."), nil
	}

	return "", nil
}

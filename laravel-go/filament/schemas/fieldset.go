package schemas

import "github.com/filamentphp/filament-laravel-go"

// Fieldset groups components under a legend with an optional border.
type Fieldset = filament.Fieldset

// NewFieldset returns a fieldset with this label and two columns from 64rem wide.
// An empty label removes the legend.
func NewFieldset[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *Fieldset {
	return filament.NewFieldset(label)
}

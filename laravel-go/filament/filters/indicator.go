package filters

import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
)

// Indicator describes an applied filter or one of its fields.
type Indicator = filament.Indicator

// NewIndicator starts a removable filter indicator.
func NewIndicator[V string | func(context.Context) (string, error)](label V) *Indicator {
	return filament.NewIndicator(label)
}

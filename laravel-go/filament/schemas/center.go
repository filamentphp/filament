package schemas

import "github.com/filamentphp/filament-laravel-go"

// Center centers its schema horizontally and vertically in the available space.
type Center = filament.CenterComponent

// NewCenter returns a centered layout without a width limit.
func NewCenter() *Center { return filament.NewCenter() }

package tables

import "github.com/filamentphp/filament-laravel-go"

// Toolbar is a flexible row in a table header or footer.
type Toolbar = filament.FlexComponent

// NewToolbar arranges controls and ordinary components in a row.
func NewToolbar(components ...filament.Component) *Toolbar {
	return filament.NewTableToolbar(components...)
}

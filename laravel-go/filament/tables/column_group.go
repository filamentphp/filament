package tables

import "github.com/filamentphp/filament-laravel-go"

// ColumnGroup shows one heading over several adjacent columns.
type ColumnGroup = filament.ColumnGroup

// NewColumnGroup shows the label over the columns.
func NewColumnGroup(label string, columns ...filament.Column) *ColumnGroup {
	return filament.NewColumnGroup(label, columns...)
}

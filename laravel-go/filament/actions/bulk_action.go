package actions

import "github.com/filamentphp/filament-laravel-go"

// BulkAction runs a registered handler for a table selection.
type BulkAction = filament.BulkAction

// NewBulkAction places a registered record handler on a resource table.
func NewBulkAction(handler filament.BulkActionHandler) *BulkAction {
	return filament.NewBulkAction(handler)
}

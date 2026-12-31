package actions

import "github.com/filamentphp/filament-laravel-go"

// BulkAction runs an inline callback or registered handler for a table selection.
type BulkAction = filament.BulkAction

// NewBulkAction takes a key for an inline callback or a registered record handler.
func NewBulkAction(handler any) *BulkAction {
	return filament.NewBulkAction(handler)
}

// NewDeleteBulkAction deletes the selected table records after confirmation.
func NewDeleteBulkAction() *BulkAction { return filament.NewDeleteBulkAction() }

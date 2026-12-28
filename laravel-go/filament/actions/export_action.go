package actions

import "github.com/filamentphp/filament-laravel-go"

// NewExportAction exports the filtered records from a resource table.
func NewExportAction() *Action { return filament.NewExportAction() }

// NewExportBulkAction exports the selected records from a resource table.
func NewExportBulkAction() *Action { return filament.NewExportBulkAction() }

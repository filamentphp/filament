package actions

import "github.com/filamentphp/filament-laravel-go"

// NewExportAction exports a model or the filtered records from a table.
func NewExportAction() *Action { return filament.NewExportAction() }

// NewExportBulkAction exports the selected records from a table.
func NewExportBulkAction() *Action { return filament.NewExportBulkAction() }

// Package exports provides column definitions for resource exports.
package exports

import "github.com/filamentphp/filament-laravel-go"

// ExportColumn describes one named or calculated value in an export.
type ExportColumn = filament.ExportColumn

// Exporter declares the columns available to a resource's export actions.
type Exporter = filament.Exporter

// ExportFormat identifies the spreadsheet format by its file extension.
type ExportFormat = filament.ExportFormat

// Supported spreadsheet formats.
const (
	CSV  = filament.ExportFormatCSV
	XLSX = filament.ExportFormatXLSX
)

// NewExportColumn starts a column with a heading derived from its name.
func NewExportColumn(name string) *ExportColumn { return filament.NewExportColumn(name) }

// NewExportColumnFromAttribute uses the attribute's label, options and read permissions.
func NewExportColumnFromAttribute(attribute filament.HasAttribute) *ExportColumn {
	return filament.NewExportColumnFromAttribute(attribute)
}

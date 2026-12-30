// Package imports defines CSV importers and their column mappings.
package imports

import "github.com/filamentphp/filament-laravel-go"

// Importer declares the target model and the columns available for CSV mapping.
type Importer[T any] = filament.Importer[T]

// ImportColumn defines how to map, validate and write a CSV value.
type ImportColumn = filament.ImportColumn

// Resolution is the decision returned by ResolveRecord for one row. Use Create, Update or Skip.
type Resolution[T any] = filament.ImportResolution[T]

// RowImportFailed provides a safe, user-facing explanation for one rejected row.
type RowImportFailed = filament.RowImportFailed

// NewImportColumn starts a column that writes to the named field by default.
func NewImportColumn(name string) *ImportColumn { return filament.NewImportColumn(name) }

// NewImportColumnFromAttribute inherits the attribute's label, validation rules and write permissions.
func NewImportColumnFromAttribute(attribute filament.HasAttribute) *ImportColumn {
	return filament.NewImportColumnFromAttribute(attribute)
}

// Create selects a new record for the row, the default when ResolveRecord is absent.
func Create[T any]() Resolution[T] { return filament.ImportCreate[T]() }

// Update selects an existing record by key for the worker to reload within the current scope.
func Update[T any](record T) Resolution[T] { return filament.ImportUpdate(record) }

// Skip counts the row as skipped without saving a record or reporting a failure.
func Skip[T any]() Resolution[T] { return filament.ImportSkip[T]() }

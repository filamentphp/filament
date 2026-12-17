// Package tables displays resource lists and records supplied by an application.
package tables

import "github.com/filamentphp/filament-laravel-go"

// Table displays records in a page or form schema.
type Table = filament.Table

// NewTable starts a table with the default component key "table".
func NewTable() *Table { return filament.NewTable() }

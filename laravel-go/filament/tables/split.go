package tables

import "github.com/filamentphp/filament-laravel-go"

// Split arranges children side by side.
type Split = filament.TableSplit

// NewSplit starts a row at every viewport width.
func NewSplit(children ...filament.ColumnLayout) *Split { return filament.NewTableSplit(children...) }

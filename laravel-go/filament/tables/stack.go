package tables

import "github.com/filamentphp/filament-laravel-go"

// Stack places children one above another.
type Stack = filament.TableStack

// NewStack starts a stack aligned to the start with no gap.
func NewStack(children ...filament.ColumnLayout) *Stack { return filament.NewTableStack(children...) }

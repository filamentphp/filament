package tables

import "github.com/filamentphp/filament-laravel-go"

// Panel groups children in a bordered panel.
type Panel = filament.TablePanel

// NewPanel starts a panel with the given columns and nested layouts.
func NewPanel(children ...filament.ColumnLayout) *Panel { return filament.NewTablePanel(children...) }

package tables

import "github.com/filamentphp/filament-laravel-go"

// Grid lays out a row's children in responsive tracks.
type Grid = filament.TableGrid

// NewGrid takes a count at lg or counts by breakpoint.
func NewGrid[V int | filament.Columns](columns V) *Grid { return filament.NewTableGrid(columns) }

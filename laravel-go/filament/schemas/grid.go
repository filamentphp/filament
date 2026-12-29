package schemas

import "github.com/filamentphp/filament-laravel-go"

// Grid arranges a schema in responsive columns without a heading or border.
type Grid = filament.Grid

// NewGrid uses two columns from 64rem unless the grid or its schema specifies columns.
func NewGrid() *Grid { return filament.NewGrid() }

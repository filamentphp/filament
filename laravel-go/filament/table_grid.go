package filament

import "maps"

// TableGrid lays out a row's children in responsive tracks.
type TableGrid struct{ columnGroupBase[*TableGrid] }

// NewTableGrid starts a grid with a count at lg or counts by breakpoint.
func NewTableGrid[V int | Columns](columns V) *TableGrid {
	grid := &TableGrid{}
	grid.columnGroupBase = newColumnGroup(grid, "grid", nil)

	return grid.Columns(columns)
}

// Columns updates the given breakpoints, retaining the other counts.
func (g *TableGrid) Columns[V int | Columns](columns V) *TableGrid {
	next := NewColumns(columns)
	if next == nil {
		next = Columns{"lg": 1}
	}
	if g.layout.group.columns == nil {
		g.layout.group.columns = next
	} else {
		maps.Copy(g.layout.group.columns, next)
	}

	return g
}

// WithoutColumns removes specified counts, or the lg count set by an int.
func (g *TableGrid) WithoutColumns(breakpoints ...Breakpoint) *TableGrid {
	if len(breakpoints) == 0 {
		breakpoints = []Breakpoint{BreakpointLg}
	}
	for _, breakpoint := range breakpoints {
		delete(g.layout.group.columns, string(breakpoint))
	}

	return g
}

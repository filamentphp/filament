package filament

// Grid arranges a schema in responsive columns without a heading or border.
type Grid struct {
	ComponentBase[*Grid]
}

// NewGrid uses two columns from 64rem unless the grid or its schema specifies columns.
func NewGrid() *Grid {
	grid := &Grid{}
	grid.ComponentBase = NewComponentBase(grid)
	grid.childLayout.defaultColumns = 2

	return grid
}

// Node returns the grid's type.
func (g *Grid) Node() Node { return Node{Type: "grid"} }

// LocalItemSupport allows grids in local repeater items.
func (g *Grid) LocalItemSupport() LocalItemSupport { return LocalItemSupport{Component: g} }

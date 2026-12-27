package filament

// GridDirection controls the order of options in a grid.
type GridDirection string

const (
	// GridDirectionColumn fills each column before starting the next one.
	GridDirectionColumn GridDirection = "column"
	// GridDirectionRow fills each row before starting the next one.
	GridDirectionRow GridDirection = "row"
)

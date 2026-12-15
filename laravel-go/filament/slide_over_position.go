package filament

// SlideOverPosition is the edge of the screen a slide-over opens from, in the reading direction.
type SlideOverPosition string

const (
	// SlideOverPositionStart opens the slide-over from the start edge.
	SlideOverPositionStart SlideOverPosition = "start"
	// SlideOverPositionEnd opens the slide-over from the end edge, as by default.
	SlideOverPositionEnd SlideOverPosition = "end"
)

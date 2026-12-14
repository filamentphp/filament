package filament

// Alignment positions an entry's content or a [Repeater]'s add button.
type Alignment string

const (
	// AlignmentStart is the start of the line, as by default.
	AlignmentStart Alignment = "start"
	// AlignmentCenter is the middle.
	AlignmentCenter Alignment = "center"
	// AlignmentEnd is the end of the line.
	AlignmentEnd Alignment = "end"
)

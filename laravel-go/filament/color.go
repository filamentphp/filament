package filamentlaravel

// Color is a semantic color from the theme's palettes.
type Color string

const (
	// ColorGray is neutral text, which is the default.
	ColorGray Color = "gray"
	// ColorPrimary is the panel's primary color.
	ColorPrimary Color = "primary"
	// ColorSuccess indicates a successful outcome.
	ColorSuccess Color = "success"
	// ColorInfo is informational content.
	ColorInfo Color = "info"
	// ColorWarning indicates a warning.
	ColorWarning Color = "warning"
	// ColorDanger indicates an error or destructive outcome.
	ColorDanger Color = "danger"
)

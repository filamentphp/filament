package filament

// SubNavigationPosition is where wide screens show a page's sub-navigation.
// Small screens always show it as a menu above the page header.
type SubNavigationPosition string

const (
	// SubNavigationPositionStart shows the sub-navigation beside the content, at the start, as by default.
	SubNavigationPositionStart SubNavigationPosition = "start"
	// SubNavigationPositionEnd shows the sub-navigation beside the content, at the end.
	SubNavigationPositionEnd SubNavigationPosition = "end"
	// SubNavigationPositionTop shows the sub-navigation as tabs above the content.
	SubNavigationPositionTop SubNavigationPosition = "top"
)

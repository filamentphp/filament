package filament

import (
	"fmt"
	"regexp"
)

var colorName = regexp.MustCompile(`^[a-z][a-z0-9-]*$`)

// Color names a semantic color, a Tailwind palette or a custom stylesheet color.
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

// Tailwind CSS 4.1 palettes.
const (
	ColorRed     Color = "red"
	ColorOrange  Color = "orange"
	ColorAmber   Color = "amber"
	ColorYellow  Color = "yellow"
	ColorLime    Color = "lime"
	ColorGreen   Color = "green"
	ColorEmerald Color = "emerald"
	ColorTeal    Color = "teal"
	ColorCyan    Color = "cyan"
	ColorSky     Color = "sky"
	ColorBlue    Color = "blue"
	ColorIndigo  Color = "indigo"
	ColorViolet  Color = "violet"
	ColorPurple  Color = "purple"
	ColorFuchsia Color = "fuchsia"
	ColorPink    Color = "pink"
	ColorRose    Color = "rose"
	ColorSlate   Color = "slate"
	ColorZinc    Color = "zinc"
	ColorNeutral Color = "neutral"
	ColorStone   Color = "stone"
)

// ColorProp validates a color and retains its browser expression.
func ColorProp(ctx *Context, setting Prop[Color], component string) (any, error) {
	color, err := setting.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if !colorName.MatchString(string(color)) {
		return nil, fmt.Errorf("filament: unsupported %s color [%q]", component, color)
	}

	return ResolvedProp(color, setting), nil
}

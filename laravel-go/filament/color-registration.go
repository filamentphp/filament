package filament

import (
	"regexp"
	"slices"
)

// ColorRegistration declares a stylesheet name and format, not color values.
type ColorRegistration struct {
	name   string
	format string
	shades []int
}

var colorName = regexp.MustCompile(`^[a-z][a-z0-9-]*$`)

// SingleColor registers one exact shade for both modes.
func SingleColor(name string) ColorRegistration {
	return newColorRegistration(name, "single", nil)
}

// PairedColor registers explicit light and dark shades.
func PairedColor(name string) ColorRegistration {
	return newColorRegistration(name, "pair", nil)
}

// PaletteColor registers existing stylesheet shades. Invalid configuration panics.
func PaletteColor(name string, shades ...int) ColorRegistration {
	if len(shades) == 0 {
		panic("filament: a palette needs shades")
	}
	seen := map[int]bool{}
	for _, shade := range shades {
		if shade < 0 || shade > 1000 || seen[shade] {
			panic("filament: palette shades must be distinct integers from 0 to 1000")
		}
		seen[shade] = true
	}

	return newColorRegistration(name, "palette", shades)
}

// Color returns the typed name accepted by existing Text settings and expressions.
func (registration ColorRegistration) Color() Color {
	return Color(registration.name)
}

func newColorRegistration(name, format string, shades []int) ColorRegistration {
	if !colorName.MatchString(name) {
		panic("filament: invalid color name " + name)
	}

	return ColorRegistration{name: name, format: format, shades: slices.Clone(shades)}
}

type colorRegistration struct {
	Name   string `json:"name"`
	Format string `json:"format"`
	Shades []int  `json:"shades,omitempty"`
}

type colorRegistryKey struct{}

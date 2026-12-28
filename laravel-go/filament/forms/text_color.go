package forms

import (
	"cmp"
	"regexp"
	"slices"

	"github.com/filamentphp/filament-laravel-go"
)

// TextColor names a preset. Color defaults to Name, and DarkColor to Color.
type TextColor struct {
	Name, Label, Color, DarkColor string
}

// DefaultTextColors returns the editor's light and dark Tailwind shades in menu order.
func DefaultTextColors() []TextColor {
	return []TextColor{
		{"slate", "Slate", "oklch(0.446 0.043 257.281)", "oklch(0.704 0.04 256.788)"},
		{"gray", "Gray", "oklch(0.446 0.03 256.802)", "oklch(0.707 0.022 261.325)"},
		{"zinc", "Zinc", "oklch(0.442 0.017 285.786)", "oklch(0.705 0.015 286.067)"},
		{"neutral", "Neutral", "oklch(0.439 0 0)", "oklch(0.708 0 0)"},
		{"stone", "Stone", "oklch(0.444 0.011 73.639)", "oklch(0.709 0.01 56.259)"},
		{"mauve", "Mauve", "oklch(0.435 0.029 321.78)", "oklch(0.711 0.019 323.02)"},
		{"olive", "Olive", "oklch(0.466 0.025 107.3)", "oklch(0.737 0.021 106.9)"},
		{"mist", "Mist", "oklch(0.45 0.017 213.2)", "oklch(0.723 0.014 214.4)"},
		{"taupe", "Taupe", "oklch(0.438 0.017 39.3)", "oklch(0.714 0.014 41.2)"},
		{"red", "Red", "oklch(0.577 0.245 27.325)", "oklch(0.704 0.191 22.216)"},
		{"orange", "Orange", "oklch(0.646 0.222 41.116)", "oklch(0.75 0.183 55.934)"},
		{"amber", "Amber", "oklch(0.666 0.179 58.318)", "oklch(0.828 0.189 84.429)"},
		{"yellow", "Yellow", "oklch(0.681 0.162 75.834)", "oklch(0.852 0.199 91.936)"},
		{"lime", "Lime", "oklch(0.648 0.2 131.684)", "oklch(0.841 0.238 128.85)"},
		{"green", "Green", "oklch(0.627 0.194 149.214)", "oklch(0.792 0.209 151.711)"},
		{"emerald", "Emerald", "oklch(0.596 0.145 163.225)", "oklch(0.765 0.177 163.223)"},
		{"teal", "Teal", "oklch(0.6 0.118 184.704)", "oklch(0.777 0.152 181.912)"},
		{"cyan", "Cyan", "oklch(0.609 0.126 221.723)", "oklch(0.789 0.154 211.53)"},
		{"sky", "Sky", "oklch(0.588 0.158 241.966)", "oklch(0.746 0.16 232.661)"},
		{"blue", "Blue", "oklch(0.546 0.245 262.881)", "oklch(0.707 0.165 254.624)"},
		{"indigo", "Indigo", "oklch(0.511 0.262 276.966)", "oklch(0.673 0.182 276.935)"},
		{"violet", "Violet", "oklch(0.541 0.281 293.009)", "oklch(0.702 0.183 293.541)"},
		{"purple", "Purple", "oklch(0.558 0.288 302.321)", "oklch(0.714 0.203 305.504)"},
		{"fuchsia", "Fuchsia", "oklch(0.591 0.293 322.896)", "oklch(0.74 0.238 322.16)"},
		{"pink", "Pink", "oklch(0.592 0.249 0.584)", "oklch(0.718 0.202 349.761)"},
		{"rose", "Rose", "oklch(0.586 0.253 17.585)", "oklch(0.712 0.194 13.428)"},
	}
}

// Palettes can mix DefaultTextColors with application presets. Match the
// entire value so reusing a name or replacing a label doesn't translate it.
var defaultTextColor = func() map[TextColor]bool {
	defaults := map[TextColor]bool{}
	for _, preset := range DefaultTextColors() {
		defaults[preset] = true
	}

	return defaults
}()

var (
	richColor     = regexp.MustCompile(`^(?:#(?:[a-fA-F0-9]{3,4}|[a-fA-F0-9]{6}|[a-fA-F0-9]{8})|[a-zA-Z]+|(?i:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\([a-zA-Z0-9.,% +/-]+\))$`)
	richColorName = regexp.MustCompile(`^[a-zA-Z0-9_-]{1,128}$`)
)

func safeColor(value string) bool { return len(value) <= 128 && richColor.MatchString(value) }

type colorPalette interface{ []TextColor | [][2]string }

func textColors[V colorPalette](value V) []TextColor {
	if colors, ok := any(value).([]TextColor); ok {
		return slices.Clone(colors)
	}
	colors := make([]TextColor, len(value))
	for index, pair := range any(value).([][2]string) {
		colors[index] = TextColor{Name: pair[0], Label: pair[1]}
	}

	return colors
}

// TextColors sets the presets shared by editors and renderers.
func (c *RichContent) TextColors[V colorPalette](colors V) *RichContent {
	c.colors = textColors(colors)

	return c
}

// WithoutTextColors restores the default palette.
func (c *RichContent) WithoutTextColors() *RichContent { return c.TextColors(DefaultTextColors()) }

// CustomTextColors allows the editor to offer a custom hex input alongside presets.
func (c *RichContent) CustomTextColors(condition bool) *RichContent {
	c.customColors = condition

	return c
}

// HasCustomTextColors reports whether the custom hex input is available by default.
func (c *RichContent) HasCustomTextColors() bool { return c.customColors }

// TextColors overrides the shared presets on this editor.
func (r *RichEditor) TextColors[V colorPalette | func(*filament.Context) ([]TextColor, error)](colors V) *RichEditor {
	switch value := any(colors).(type) {
	case [][2]string:
		r.colors = new(filament.NewProp[[]TextColor](textColors(value)))
	case []TextColor:
		r.colors = new(filament.NewProp[[]TextColor](slices.Clone(value)))
	default:
		r.colors = new(filament.NewProp[[]TextColor](value))
	}

	return r
}

// WithoutTextColors restores the shared palette.
func (r *RichEditor) WithoutTextColors() *RichEditor {
	r.colors = nil

	return r
}

// CustomTextColors overrides whether users may enter a custom hex color.
func (r *RichEditor) CustomTextColors[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](condition V) *RichEditor {
	r.customColors = new(filament.NewProp[bool](condition))

	return r
}

// WithoutCustomTextColors restores the shared setting.
func (r *RichEditor) WithoutCustomTextColors() *RichEditor {
	r.customColors = nil

	return r
}

// TextColors overrides the palette for display only.
func (r *RichContentRenderer) TextColors[V colorPalette](colors V) *RichContentRenderer {
	r.colors = new(textColors(colors))

	return r
}

// WithoutTextColors restores the shared palette.
func (r *RichContentRenderer) WithoutTextColors() *RichContentRenderer {
	r.colors = nil

	return r
}

type colorPair struct {
	Color     string `json:"color"`
	DarkColor string `json:"darkColor"`
}

func (c *RichContent) palette() map[string]colorPair {
	palette := make(map[string]colorPair, len(c.colors))
	for _, preset := range c.colors {
		color := cmp.Or(preset.Color, preset.Name)
		palette[preset.Name] = colorPair{color, cmp.Or(preset.DarkColor, color)}
	}

	return palette
}

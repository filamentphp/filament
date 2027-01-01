package forms

import (
	"cmp"
	"encoding/json"
	"fmt"
	"maps"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// ColorFormat is how a [ColorPicker] writes the colors users pick.
type ColorFormat string

// Supported color formats.
const (
	ColorFormatHex  ColorFormat = "hex"
	ColorFormatHSL  ColorFormat = "hsl"
	ColorFormatRGB  ColorFormat = "rgb"
	ColorFormatRGBA ColorFormat = "rgba"
)

var colorFormats = []ColorFormat{ColorFormatHex, ColorFormatHSL, ColorFormatRGB, ColorFormatRGBA}

// ColorPicker is a text input with a panel for picking a color. Its value
// is the color as text in its format, or nil.
type ColorPicker struct {
	filament.FieldBase[*ColorPicker]
	filament.Affixes[*ColorPicker]

	value              filament.Prop[string]
	format             filament.Prop[ColorFormat]
	placeholder        filament.Prop[string]
	readOnly           filament.Prop[bool]
	presetColors       filament.Prop[[][2]string]
	eyeDropper         filament.Prop[bool]
	copyable           filament.Prop[bool]
	copyMessage        filament.Prop[string]
	loadingPlaceholder filament.Prop[filament.HTMLString]
}

var _ filament.Field = (*ColorPicker)(nil)

// NewColorPicker returns a color picker for the form value name, which
// writes colors in [ColorFormatHex] until [ColorPicker.Format] sets another.
func NewColorPicker(name string) *ColorPicker {
	field := &ColorPicker{format: filament.NewProp[ColorFormat](ColorFormatHex)}
	field.FieldBase = filament.NewFieldBase(field, "color-picker", name)
	field.Affixes = NewAffixes(field)
	fields.DescribeInputUsing(field, func(required bool) map[string]any {
		schema := map[string]any{"type": "string"}
		if required {
			// Empty optional text is submitted as nil.
			schema["minLength"] = 1
		}

		return schema
	}, nil, func() bool {
		value, fixed := field.value.Value()

		return !fixed || value != ""
	})

	return field
}

// Default sets the color the field starts with when the form has none.
func (c *ColorPicker) Default[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](value V) *ColorPicker {
	c.value = filament.NewProp[string](value)

	return c
}

// Format sets how colors picked in the panel are written: a [ColorFormat] or
// a callback that works it out from ctx each time the form renders.
func (c *ColorPicker) Format[V ColorFormat | func(ctx *filament.Context) (ColorFormat, error)](format V) *ColorPicker {
	c.format = filament.NewProp[ColorFormat](format)

	return c
}

// Hex writes colors in [ColorFormatHex], such as #3b82f6.
func (c *ColorPicker) Hex() *ColorPicker { return c.Format(ColorFormatHex) }

// HSL writes colors in [ColorFormatHSL], such as hsl(210, 80%, 50%).
func (c *ColorPicker) HSL() *ColorPicker { return c.Format(ColorFormatHSL) }

// RGB writes colors in [ColorFormatRGB], such as rgb(59, 130, 246).
func (c *ColorPicker) RGB() *ColorPicker { return c.Format(ColorFormatRGB) }

// RGBA writes colors in [ColorFormatRGBA], such as rgba(59, 130, 246, 0.5),
// with an opacity slider in the panel.
func (c *ColorPicker) RGBA() *ColorPicker { return c.Format(ColorFormatRGBA) }

// Placeholder sets the text shown while the input is empty.
func (c *ColorPicker) Placeholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) *ColorPicker {
	c.placeholder = filament.NewProp[string](placeholder)

	return c
}

// ReadOnly lets the user focus and copy the value but not change it. The
// value still validates and submits.
func (c *ColorPicker) ReadOnly[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](condition V) *ColorPicker {
	c.readOnly = filament.NewProp[bool](condition)

	return c
}

// PresetColors lists colors below the picker for users to choose: a list
// of colors, color and label pairs, or a callback that returns either. A
// color without a label is its own label. Presets are saved exactly as
// written.
func (c *ColorPicker) PresetColors[V []string | [][2]string | func(ctx *filament.Context) ([]string, error) | func(ctx *filament.Context) ([][2]string, error)](colors V) *ColorPicker {
	switch colors := any(colors).(type) {
	case []string:
		c.presetColors = filament.NewProp[[][2]string](colorPairs(colors))
	case [][2]string:
		c.presetColors = filament.NewProp[[][2]string](slices.Clone(colors))
	case func(*filament.Context) ([]string, error):
		if colors == nil {
			panic("filament: PresetColors takes a callback, not nil")
		}
		c.presetColors = filament.NewProp[[][2]string](func(ctx *filament.Context) ([][2]string, error) {
			list, err := colors(ctx)

			return colorPairs(list), err
		})
	case func(*filament.Context) ([][2]string, error):
		c.presetColors = filament.NewProp[[][2]string](colors)
	}

	return c
}

// EyeDropper adds a button that picks a color from anywhere on the screen,
// in browsers that support it.
func (c *ColorPicker) EyeDropper[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](condition V) *ColorPicker {
	c.eyeDropper = filament.NewProp[bool](condition)

	return c
}

// Copyable adds a button that copies the color to the clipboard.
func (c *ColorPicker) Copyable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](condition V) *ColorPicker {
	c.copyable = filament.NewProp[bool](condition)

	return c
}

// CopyMessage sets the message shown after copying, the text input's copy
// message by default or when it's empty.
func (c *ColorPicker) CopyMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *ColorPicker {
	c.copyMessage = filament.NewProp[string](message)

	return c
}

// LoadingPlaceholder shows trusted decorative HTML while the picker loads.
func (c *ColorPicker) LoadingPlaceholder[V filament.HTMLString | func(ctx *filament.Context) (filament.HTMLString, error)](html V) *ColorPicker {
	c.loadingPlaceholder = filament.NewProp[filament.HTMLString](html)

	return c
}

// LocalItemSupport lets the browser add repeater items when the picker's
// settings need no callbacks.
func (c *ColorPicker) LocalItemSupport() filament.LocalItemSupport {
	if filament.HasCallbacks(c.format, c.placeholder, c.readOnly, c.presetColors, c.eyeDropper, c.copyable,
		c.copyMessage, c.loadingPlaceholder) || c.HasAffixCallbacks() {
		return filament.LocalItemSupport{}
	}
	_, fixed := c.value.Value()

	return filament.LocalItemSupport{Component: c, FixedDefault: fixed}
}

// ShowsConflictValues allows comparing the color with a newer version.
func (c *ColorPicker) ShowsConflictValues(*filament.Context) (bool, error) {
	return true, nil
}

// DefaultState starts with empty text unless Default sets another color.
func (c *ColorPicker) DefaultState(ctx *filament.Context) (any, error) {
	return c.value.Resolve(ctx)
}

// BrowserState converts filled numbers to text.
func (c *ColorPicker) BrowserState(_ *filament.Context, value any) (any, error) {
	if number, ok := value.(json.Number); ok {
		return number.String(), nil
	}

	return value, nil
}

// SubmittedState submits empty text as nil.
func (c *ColorPicker) SubmittedState(_ *filament.Context, value any) (any, error) {
	if value == "" {
		return nil, nil
	}

	return value, nil
}

// Validate rejects a fixed format the picker doesn't write.
func (c *ColorPicker) Validate() error {
	if format, fixed := c.format.Value(); fixed && !slices.Contains(colorFormats, format) {
		return unsupportedColorFormat(format)
	}

	return c.FieldBase.Validate()
}

// ValidateState checks that the value is text. The field's own rules, such
// as [filament.FieldBase.HexColor], check its format.
func (c *ColorPicker) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	text, ok := value.(string)
	if !ok && value != nil {
		return field.ValidationMessage("string", localization.Get(ctx, "The :attribute field must be a string.")), nil
	}

	if strings.TrimSpace(text) == "" {
		return field.RequiredError(nil), nil
	}

	return "", nil
}

// Props returns the picker's format, presets, placeholder, affixes and
// eye dropper and copy settings for the current form state.
func (c *ColorPicker) Props(ctx *filament.Context, _ filament.ResolvedField) (any, error) {
	format, err := c.format.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if !slices.Contains(colorFormats, format) {
		return nil, unsupportedColorFormat(format)
	}

	pairs, err := c.presetColors.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	presets := make([]map[string]string, len(pairs))
	for index, pair := range pairs {
		presets[index] = map[string]string{"color": pair[0], "label": cmp.Or(pair[1], pair[0])}
	}

	props := map[string]any{
		"format":       format,
		"placeholder":  filament.MapProp(c.placeholder, wire.TextOrNull),
		"readOnly":     c.readOnly,
		"presetColors": presets,
		"eyeDropper":   c.eyeDropper,
		"copyable":     c.copyable,
		"copyMessage": filament.MapProp(c.copyMessage, func(message string) any {
			return cmp.Or(message, localization.Get(ctx, "filament-forms::components.text_input.actions.copy.message"))
		}),
		"loadingPlaceholder": filament.MapProp(c.loadingPlaceholder, func(html filament.HTMLString) any { return wire.TextOrNull(string(html)) }),
	}
	if c.HasStateCleanup() {
		props["hasStateCleanup"] = true
	}
	maps.Copy(props, c.AffixProps())

	return props, nil
}

func colorPairs(colors []string) [][2]string {
	pairs := make([][2]string, len(colors))
	for index, color := range colors {
		pairs[index] = [2]string{color, ""}
	}

	return pairs
}

func unsupportedColorFormat(format ColorFormat) error {
	return fmt.Errorf("filament: unsupported color picker format [%q]", format)
}

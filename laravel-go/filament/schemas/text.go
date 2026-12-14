package schemas

import (
	"fmt"
	"regexp"

	"github.com/filamentphp/filament-laravel-go"
)

var colorName = regexp.MustCompile(`^[a-z][a-z0-9-]*$`)

// TextSize is a schema text's font size.
type TextSize string

const (
	// TextSizeXs is extra small text.
	TextSizeXs TextSize = "xs"
	// TextSizeSm is small text.
	TextSizeSm TextSize = "sm"
	// TextSizeMd is medium text.
	TextSizeMd TextSize = "md"
	// TextSizeLg is large text.
	TextSizeLg TextSize = "lg"
	// TextSizeXl is extra large text.
	TextSizeXl TextSize = "xl"
)

// TextWeight is a schema text's font weight.
type TextWeight string

const (
	// TextWeightNormal is normal weight.
	TextWeightNormal TextWeight = "normal"
	// TextWeightMedium is medium weight.
	TextWeightMedium TextWeight = "medium"
	// TextWeightSemibold is semibold weight.
	TextWeightSemibold TextWeight = "semibold"
	// TextWeightBold is bold weight.
	TextWeightBold TextWeight = "bold"
)

// Text shows a paragraph of text. It embeds [filament.ComponentBase] for its key and
// whether it's hidden or disabled.
type Text struct {
	filament.ComponentBase[*Text]

	content filament.Prop[string]
	color   filament.Prop[filament.Color]
	size    *filament.Prop[TextSize]
	weight  *filament.Prop[TextWeight]
	badge   filament.Prop[bool]
}

// NewText returns text with this content.
func NewText(content string) *Text {
	text := &Text{
		content: filament.NewProp[string](content),
		color:   filament.NewProp[filament.Color](filament.ColorGray),
	}
	text.ComponentBase = filament.NewLeafComponentBase(text, "text")

	return text
}

// Content sets the content: a string, a callback that works it out from
// ctx each time the text renders, such as a summary of the form's state, or
// an [filament.Expression] the browser follows as the user changes the form.
func (t *Text) Content[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](content V) *Text {
	t.content = filament.NewProp[string](content)

	return t
}

// Color sets the text color: a Color, a callback that works it out from
// ctx, or an Expression the browser follows. Defaults to ColorGray.
func (t *Text) Color[V filament.Color | func(ctx *filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *Text {
	t.color = filament.NewProp[filament.Color](color)

	return t
}

// Size sets the font size: a TextSize, a callback, or an expression.
// Without a size, ordinary text and badges use their shared typography defaults.
func (t *Text) Size[V TextSize | func(ctx *filament.Context) (TextSize, error) | filament.Expression[TextSize]](size V) *Text {
	setting := filament.NewProp[TextSize](size)
	t.size = &setting

	return t
}

// Weight sets the font weight: a TextWeight, a callback, or an expression.
// Without a weight, ordinary text and badges use their shared typography defaults.
func (t *Text) Weight[V TextWeight | func(ctx *filament.Context) (TextWeight, error) | filament.Expression[TextWeight]](weight V) *Text {
	setting := filament.NewProp[TextWeight](weight)
	t.weight = &setting

	return t
}

// Badge sets whether the text appears as a noninteractive badge. Defaults to false.
func (t *Text) Badge[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](badge V) *Text {
	t.badge = filament.NewProp[bool](badge)

	return t
}

// Node returns the text's type.
func (t *Text) Node() filament.Node {
	return filament.Node{Type: "text"}
}

// Render returns the text with its content for the request and the form's
// state in ctx.
func (t *Text) Render(ctx *filament.Context) (filament.Node, error) {
	color, err := t.color.Resolve(ctx)
	if err != nil {
		return filament.Node{}, err
	}
	if !colorName.MatchString(string(color)) {
		return filament.Node{}, fmt.Errorf("filament: unsupported text color [%q]", color)
	}

	size, err := resolveTextSize(ctx, t.size)
	if err != nil {
		return filament.Node{}, err
	}

	props := map[string]any{
		"content": t.content, "color": filament.ResolvedProp(color, t.color), "size": size, "weight": nil, "badge": t.badge,
	}
	if t.weight != nil {
		weight, err := t.weight.Resolve(ctx)
		if err != nil {
			return filament.Node{}, err
		}
		switch weight {
		case TextWeightNormal, TextWeightMedium, TextWeightSemibold, TextWeightBold:
		default:
			return filament.Node{}, fmt.Errorf("filament: unsupported text weight [%q]", weight)
		}
		props["weight"] = filament.ResolvedProp(weight, *t.weight)
	}

	return filament.Node{Type: "text", Props: props}, nil
}

func resolveTextSize(ctx *filament.Context, setting *filament.Prop[TextSize]) (any, error) {
	if setting == nil {
		return nil, nil
	}

	size, err := setting.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	switch size {
	case TextSizeXs, TextSizeSm, TextSizeMd, TextSizeLg, TextSizeXl:
		return filament.ResolvedProp(size, *setting), nil
	default:
		return nil, fmt.Errorf("filament: unsupported text size [%q]", size)
	}
}

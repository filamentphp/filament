package filament

import "fmt"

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

// Text shows a paragraph of text. It embeds [ComponentBase] for its key and
// whether it's hidden or disabled.
type Text struct {
	ComponentBase[*Text]

	content Prop[string]
	color   Prop[Color]
	size    *Prop[TextSize]
	weight  *Prop[TextWeight]
	badge   Prop[bool]
}

// NewText returns text with this content.
func NewText(content string) *Text {
	text := &Text{
		content: fixed(content), color: fixed(ColorGray),
		badge: fixed(false),
	}
	text.ComponentBase = NewComponentBase(text)

	return text
}

// Content sets the content: a string, a callback that works it out from
// ctx each time the text renders, such as a summary of the form's state, or
// an [Expression] the browser follows as the user changes the form.
func (t *Text) Content[V string | func(ctx *Context) (string, error) | Expression[string]](content V) *Text {
	t.content = NewProp[string](content)

	return t
}

// Color sets the text color: a Color, a callback that works it out from
// ctx, or an Expression the browser follows. Defaults to ColorGray.
func (t *Text) Color[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) *Text {
	t.color = NewProp[Color](color)

	return t
}

// Size sets the font size: a TextSize, a callback, or an expression.
// Without a size, ordinary text and badges use their shared typography defaults.
func (t *Text) Size[V TextSize | func(ctx *Context) (TextSize, error) | Expression[TextSize]](size V) *Text {
	setting := NewProp[TextSize](size)
	t.size = &setting

	return t
}

// Weight sets the font weight: a TextWeight, a callback, or an expression.
// Without a weight, ordinary text and badges use their shared typography defaults.
func (t *Text) Weight[V TextWeight | func(ctx *Context) (TextWeight, error) | Expression[TextWeight]](weight V) *Text {
	setting := NewProp[TextWeight](weight)
	t.weight = &setting

	return t
}

// Badge sets whether the text appears as a noninteractive badge. Defaults to false.
func (t *Text) Badge[V bool | func(ctx *Context) (bool, error) | Expression[bool]](badge V) *Text {
	t.badge = NewProp[bool](badge)

	return t
}

// Node returns the text's type.
func (t *Text) Node() Node {
	return Node{Type: "text"}
}

// Render returns the text with its content for the request and the form's
// state in ctx.
func (t *Text) Render(ctx *Context) (Node, error) {
	color, err := t.color.Resolve(ctx)
	if err != nil {
		return Node{}, err
	}
	if !colorName.MatchString(string(color)) {
		return Node{}, fmt.Errorf("filament: unsupported text color [%q]", color)
	}

	size, err := resolveTextSize(ctx, t.size)
	if err != nil {
		return Node{}, err
	}

	props := map[string]any{
		"content": t.content, "color": ResolvedProp(color, t.color), "size": size, "weight": nil, "badge": t.badge,
	}
	if t.weight != nil {
		weight, err := t.weight.Resolve(ctx)
		if err != nil {
			return Node{}, err
		}
		switch weight {
		case TextWeightNormal, TextWeightMedium, TextWeightSemibold, TextWeightBold:
		default:
			return Node{}, fmt.Errorf("filament: unsupported text weight [%q]", weight)
		}
		props["weight"] = ResolvedProp(weight, *t.weight)
	}

	return Node{Type: "text", Props: props}, nil
}

// Check the public base's settings before traversal, since text renders no children.
func (t *Text) componentBase() *componentSettings {
	children, fixed := t.schema.Value()
	if !fixed || len(t.slots) > 0 || t.childLayout != (schemaLayoutOverrides{}) ||
		(children != nil && (len(children.components) > 0 || len(children.layout.Columns) > 0 || children.layout.Gap != GapDefault)) {
		panic("filament: text cannot contain a schema")
	}

	return &t.componentSettings
}

func resolveTextSize(ctx *Context, setting *Prop[TextSize]) (any, error) {
	if setting == nil {
		return nil, nil
	}

	size, err := setting.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	switch size {
	case TextSizeXs, TextSizeSm, TextSizeMd, TextSizeLg, TextSizeXl:
		return ResolvedProp(size, *setting), nil
	default:
		return nil, fmt.Errorf("filament: unsupported text size [%q]", size)
	}
}

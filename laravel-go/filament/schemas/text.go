package schemas

import "github.com/filamentphp/filament-laravel-go"

// Text shows a paragraph of text. It embeds [filament.ComponentBase] for its key and
// whether it's hidden or disabled.
type Text struct {
	filament.ComponentBase[*Text]

	content filament.Prop[string]
	color   filament.Prop[filament.Color]
	size    *filament.Prop[filament.TextSize]
	weight  *filament.Prop[filament.FontWeight]
	badge   filament.Prop[bool]
}

// NewText returns text with this content: a string, a callback or an
// [filament.Expression], as [Text.Content] takes.
func NewText[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](content V) *Text {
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

// Size sets the font size: a [filament.TextSize], a callback, or an expression.
// Without a size, ordinary text and badges use their shared typography defaults.
func (t *Text) Size[V filament.TextSize | func(ctx *filament.Context) (filament.TextSize, error) | filament.Expression[filament.TextSize]](size V) *Text {
	setting := filament.NewProp[filament.TextSize](size)
	t.size = &setting

	return t
}

// Weight sets the font weight: a [filament.FontWeight], a callback, or an expression.
// Without a weight, ordinary text and badges use their shared typography defaults.
func (t *Text) Weight[V filament.FontWeight | func(ctx *filament.Context) (filament.FontWeight, error) | filament.Expression[filament.FontWeight]](weight V) *Text {
	setting := filament.NewProp[filament.FontWeight](weight)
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
	color, err := filament.ColorProp(ctx, t.color, "text")
	if err != nil {
		return filament.Node{}, err
	}

	props := map[string]any{
		"content": t.content, "color": color, "size": nil, "weight": nil, "badge": t.badge,
	}
	if t.size != nil {
		size, err := filament.TextSizeProp(ctx, *t.size)
		if err != nil {
			return filament.Node{}, err
		}
		props["size"] = size
	}
	if t.weight != nil {
		weight, err := filament.FontWeightProp(ctx, *t.weight)
		if err != nil {
			return filament.Node{}, err
		}
		props["weight"] = weight
	}

	return filament.Node{Type: "text", Props: props}, nil
}

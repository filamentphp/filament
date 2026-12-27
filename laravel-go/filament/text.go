package filament

import "github.com/filamentphp/filament-laravel-go/internal/wire"

// Text shows a paragraph of text. It embeds [ComponentBase] for its key and
// whether it's hidden or disabled.
type Text struct {
	ComponentBase[*Text]

	content      any // Prop[string] or Prop[HTMLString]
	color        Prop[Color]
	size         *Prop[TextSize]
	weight       *Prop[FontWeight]
	fontFamily   *Prop[FontFamily]
	badge        Prop[bool]
	icon         Prop[string]
	iconPosition *Prop[IconPosition]
	iconSize     *Prop[IconSize]
	tooltip      *Prop[string]
	copyable     Prop[bool]
	copyMessage  Prop[string]
}

// TextContent is a plain or HTML string, a callback or a browser expression.
type TextContent interface {
	string | HTMLString | func(ctx *Context) (string, error) | func(ctx *Context) (HTMLString, error) | Expression[string]
}

// NewText returns text with the given [Text.Content].
func NewText[V TextContent](content V) *Text {
	text := &Text{color: NewProp[Color](ColorGray)}
	text.ComponentBase = NewLeafComponentBase(text, "text")

	return text.Content(content)
}

// Content sets a string, a [HTMLString], or a callback that returns
// either from ctx each time the text renders. The browser follows a string
// [Expression] as the user changes the form. An empty string clears it.
func (t *Text) Content[V TextContent](content V) *Text {
	t.content = TextContentProp(content)

	return t
}

// Color sets the text color: a Color, a callback that works it out from
// ctx, or an Expression the browser follows. Defaults to ColorGray.
func (t *Text) Color[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) *Text {
	t.color = NewProp[Color](color)

	return t
}

// Size sets the font size: a [TextSize], a callback, or an expression.
// Without a size, ordinary text and badges use their shared typography defaults.
func (t *Text) Size[V TextSize | func(ctx *Context) (TextSize, error) | Expression[TextSize]](size V) *Text {
	setting := NewProp[TextSize](size)
	t.size = &setting

	return t
}

// Weight sets the font weight: a [FontWeight], a callback, or an expression.
// Without a weight, ordinary text and badges use their shared typography defaults.
func (t *Text) Weight[V FontWeight | func(ctx *Context) (FontWeight, error) | Expression[FontWeight]](weight V) *Text {
	setting := NewProp[FontWeight](weight)
	t.weight = &setting

	return t
}

// FontFamily sets the font family: a [FontFamily], a callback, or an expression.
// Without a font family, the text uses the panel's font.
func (t *Text) FontFamily[V FontFamily | func(ctx *Context) (FontFamily, error) | Expression[FontFamily]](family V) *Text {
	setting := NewProp[FontFamily](family)
	t.fontFamily = &setting

	return t
}

// Badge sets whether the text appears as a noninteractive badge. Defaults to false.
func (t *Text) Badge[V bool | func(ctx *Context) (bool, error) | Expression[bool]](badge V) *Text {
	t.badge = NewProp[bool](badge)

	return t
}

// Icon sets an icon inside the badge: an icon name, a callback, or an
// expression. Only a [Text.Badge] shows it; plain text shows no icon. Empty
// text removes it.
func (t *Text) Icon[V string | func(ctx *Context) (string, error) | Expression[string]](icon V) *Text {
	t.icon = NewProp[string](icon)

	return t
}

// IconPosition places the badge's icon before its content, as by default, or
// after it: a [IconPosition], a callback, or an expression.
func (t *Text) IconPosition[V IconPosition | func(ctx *Context) (IconPosition, error) | Expression[IconPosition]](position V) *Text {
	setting := NewProp[IconPosition](position)
	t.iconPosition = &setting

	return t
}

// IconSize sets the size of the badge's icon, [IconSizeSmall],
// [IconSizeMedium] or [IconSizeLarge]: a size, a callback,
// or an expression. Without a size, the badge uses its default.
func (t *Text) IconSize[V IconSize | func(ctx *Context) (IconSize, error) | Expression[IconSize]](size V) *Text {
	setting := NewProp[IconSize](size)
	t.iconSize = &setting

	return t
}

// Tooltip sets supplementary text shown when the user hovers over the text:
// a string, a callback, or an expression.
func (t *Text) Tooltip[V string | func(ctx *Context) (string, error) | Expression[string]](tooltip V) *Text {
	setting := NewProp[string](tooltip)
	t.tooltip = &setting

	return t
}

// Copyable sets whether the user can copy the content to the clipboard: a
// bool, a callback, or an expression. Defaults to false.
func (t *Text) Copyable[V bool | func(ctx *Context) (bool, error) | Expression[bool]](copyable V) *Text {
	t.copyable = NewProp[bool](copyable)

	return t
}

// CopyMessage sets the message shown after copying: a string, a callback, or
// an expression. Without one, the browser shows its default message.
func (t *Text) CopyMessage[V string | func(ctx *Context) (string, error) | Expression[string]](message V) *Text {
	t.copyMessage = NewProp[string](message)

	return t
}

// Node returns the text's type.
func (t *Text) Node() Node {
	return Node{Type: "text"}
}

// Render returns the text with its content for the request and the form's
// state in ctx.
func (t *Text) Render(ctx *Context) (Node, error) {
	color, err := ColorProp(ctx, t.color, "text")
	if err != nil {
		return Node{}, err
	}

	props := map[string]any{
		"content": t.content, "color": color, "size": nil, "weight": nil, "badge": t.badge,
	}
	if t.size != nil {
		size, err := TextSizeProp(ctx, *t.size)
		if err != nil {
			return Node{}, err
		}
		props["size"] = size
	}
	if t.weight != nil {
		weight, err := FontWeightProp(ctx, *t.weight)
		if err != nil {
			return Node{}, err
		}
		props["weight"] = weight
	}
	if t.fontFamily != nil {
		fontFamily, err := OptionalChoiceProp(ctx, *t.fontFamily, "", "font family", FontFamilySans, FontFamilySerif, FontFamilyMono)
		if err != nil {
			return Node{}, err
		}
		props["fontFamily"] = fontFamily
	}
	// A blank icon is no icon, as Classic renders nothing for it.
	if icon, isFixed := t.icon.Value(); !isFixed || icon != "" {
		props["icon"] = MapProp(t.icon, wire.TextOrNull)
	}
	if t.iconPosition != nil {
		iconPosition, err := OptionalChoiceProp(ctx, *t.iconPosition, "", "icon position", IconPositionBefore, IconPositionAfter)
		if err != nil {
			return Node{}, err
		}
		props["iconPosition"] = iconPosition
	}
	if t.iconSize != nil {
		iconSize, err := IconSizeProp(ctx, *t.iconSize, "text", IconSizeSmall, IconSizeMedium, IconSizeLarge)
		if err != nil {
			return Node{}, err
		}
		props["iconSize"] = iconSize
	}
	if t.tooltip != nil {
		props["tooltip"] = MapProp(*t.tooltip, wire.TextOrNull)
	}
	if copyable, isFixed := t.copyable.Value(); !isFixed || copyable {
		props["copyable"] = t.copyable
		props["copyMessage"] = MapProp(t.copyMessage, wire.TextOrNull)
	}

	return Node{Type: "text", Props: props}, nil
}

// TextContentProp returns a plain text or HTML prop, preserving the callback's return type.
func TextContentProp[V TextContent](content V) interface{ hasCallback() bool } {
	switch any(content).(type) {
	case HTMLString, func(*Context) (HTMLString, error):
		return NewProp[HTMLString](content)
	default:
		return NewProp[string](content)
	}
}

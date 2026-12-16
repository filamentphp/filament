package schemas

import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Text shows a paragraph of text. It embeds [filament.ComponentBase] for its key and
// whether it's hidden or disabled.
type Text struct {
	filament.ComponentBase[*Text]

	content             any // filament.Prop[string] or filament.Prop[filament.HTMLString]
	color               filament.Prop[filament.Color]
	size                *filament.Prop[filament.TextSize]
	weight              *filament.Prop[filament.FontWeight]
	fontFamily          *filament.Prop[filament.FontFamily]
	badge               filament.Prop[bool]
	icon                filament.Prop[string]
	iconPosition        *filament.Prop[filament.IconPosition]
	iconSize            *filament.Prop[filament.IconSize]
	tooltip             *filament.Prop[string]
	copyable            filament.Prop[bool]
	copyMessage         filament.Prop[string]
	copyMessageDuration *filament.Prop[int]
}

type textContent interface {
	string | filament.HTMLString | func(ctx *filament.Context) (string, error) | func(ctx *filament.Context) (filament.HTMLString, error) | filament.Expression[string]
}

// NewText returns text with the given [Text.Content].
func NewText[V textContent](content V) *Text {
	text := &Text{color: filament.NewProp[filament.Color](filament.ColorGray)}
	text.ComponentBase = filament.NewLeafComponentBase(text, "text")

	return text.Content(content)
}

// Content sets a string, a [filament.HTMLString], or a callback that returns
// either from ctx each time the text renders. The browser follows a string
// [filament.Expression] as the user changes the form. An empty string clears it.
func (t *Text) Content[V textContent](content V) *Text {
	switch any(content).(type) {
	case filament.HTMLString, func(*filament.Context) (filament.HTMLString, error):
		t.content = filament.NewProp[filament.HTMLString](content)
	default:
		t.content = filament.NewProp[string](content)
	}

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

// FontFamily sets the font family: a [filament.FontFamily], a callback, or an expression.
// Without a font family, the text uses the panel's font.
func (t *Text) FontFamily[V filament.FontFamily | func(ctx *filament.Context) (filament.FontFamily, error) | filament.Expression[filament.FontFamily]](family V) *Text {
	setting := filament.NewProp[filament.FontFamily](family)
	t.fontFamily = &setting

	return t
}

// Badge sets whether the text appears as a noninteractive badge. Defaults to false.
func (t *Text) Badge[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](badge V) *Text {
	t.badge = filament.NewProp[bool](badge)

	return t
}

// Icon sets an icon inside the badge: an icon name, a callback, or an
// expression. Only a [Text.Badge] shows it; plain text shows no icon. Empty
// text removes it.
func (t *Text) Icon[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](icon V) *Text {
	t.icon = filament.NewProp[string](icon)

	return t
}

// IconPosition places the badge's icon before its content, as by default, or
// after it: a [filament.IconPosition], a callback, or an expression.
func (t *Text) IconPosition[V filament.IconPosition | func(ctx *filament.Context) (filament.IconPosition, error) | filament.Expression[filament.IconPosition]](position V) *Text {
	setting := filament.NewProp[filament.IconPosition](position)
	t.iconPosition = &setting

	return t
}

// IconSize sets the size of the badge's icon, [filament.IconSizeSmall],
// [filament.IconSizeMedium] or [filament.IconSizeLarge]: a size, a callback,
// or an expression. Without a size, the badge uses its default.
func (t *Text) IconSize[V filament.IconSize | func(ctx *filament.Context) (filament.IconSize, error) | filament.Expression[filament.IconSize]](size V) *Text {
	setting := filament.NewProp[filament.IconSize](size)
	t.iconSize = &setting

	return t
}

// Tooltip sets supplementary text shown when the user hovers over the text:
// a string, a callback, or an expression.
func (t *Text) Tooltip[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](tooltip V) *Text {
	setting := filament.NewProp[string](tooltip)
	t.tooltip = &setting

	return t
}

// Copyable sets whether the user can copy the content to the clipboard: a
// bool, a callback, or an expression. Defaults to false.
func (t *Text) Copyable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](copyable V) *Text {
	t.copyable = filament.NewProp[bool](copyable)

	return t
}

// CopyMessage sets the message shown after copying: a string, a callback, or
// an expression. Without one, the browser shows its default message.
func (t *Text) CopyMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *Text {
	t.copyMessage = filament.NewProp[string](message)

	return t
}

// CopyMessageDuration sets how many milliseconds the copy message shows: a
// positive number or a callback. Defaults to 2000.
func (t *Text) CopyMessageDuration[V int | func(ctx *filament.Context) (int, error)](milliseconds V) *Text {
	setting := filament.NewProp[int](milliseconds)
	t.copyMessageDuration = &setting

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
	if t.fontFamily != nil {
		fontFamily, err := filament.OptionalChoiceProp(ctx, *t.fontFamily, "", "font family", filament.FontFamilySans, filament.FontFamilySerif, filament.FontFamilyMono)
		if err != nil {
			return filament.Node{}, err
		}
		props["fontFamily"] = fontFamily
	}
	// A blank icon is no icon, as Classic renders nothing for it.
	if icon, isFixed := t.icon.Value(); !isFixed || icon != "" {
		props["icon"] = filament.MapProp(t.icon, wire.TextOrNull)
	}
	if t.iconPosition != nil {
		iconPosition, err := filament.OptionalChoiceProp(ctx, *t.iconPosition, "", "icon position", filament.IconPositionBefore, filament.IconPositionAfter)
		if err != nil {
			return filament.Node{}, err
		}
		props["iconPosition"] = iconPosition
	}
	if t.iconSize != nil {
		iconSize, err := filament.IconSizeProp(ctx, *t.iconSize, "text", filament.IconSizeSmall, filament.IconSizeMedium, filament.IconSizeLarge)
		if err != nil {
			return filament.Node{}, err
		}
		props["iconSize"] = iconSize
	}
	if t.tooltip != nil {
		props["tooltip"] = filament.MapProp(*t.tooltip, wire.TextOrNull)
	}
	if copyable, isFixed := t.copyable.Value(); !isFixed || copyable {
		duration := 2000
		if t.copyMessageDuration != nil {
			var err error
			if duration, err = t.copyMessageDuration.Resolve(ctx); err != nil {
				return filament.Node{}, err
			}
			if duration < 1 {
				return filament.Node{}, fmt.Errorf("filament: a text's copy message duration must be a positive number of milliseconds, got %d", duration)
			}
		}
		props["copyable"] = t.copyable
		props["copyMessage"] = filament.MapProp(t.copyMessage, wire.TextOrNull)
		props["copyMessageDuration"] = duration
	}

	return filament.Node{Type: "text", Props: props}, nil
}

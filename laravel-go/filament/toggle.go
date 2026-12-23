package filament

import (
	"go.laravel.com/validation/rule"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Toggle is an on/off switch for a boolean value, the switch-style
// alternative to a [Checkbox], which it stores and validates the same way.
type Toggle struct {
	FieldBase[*Toggle]

	value              Prop[bool]
	inline             Prop[bool]
	onIcon, offIcon    Prop[string]
	onColor, offColor  Prop[Color]
	acceptedRule       int
	declinedRule       int
	fixIndistinctState *Prop[bool]
}

var _ Field = (*Toggle)(nil)

// NewToggle returns a toggle for the form value name, off until the form
// fills it. Until [Toggle.Label] sets one, its label comes from the name:
// `is_admin` is labelled "Is admin".
func NewToggle(name string) *Toggle {
	toggle := &Toggle{
		inline:  fixed(true),
		onColor: NewProp[Color](ColorPrimary),
	}
	toggle.FieldBase = NewFieldBase(toggle, "toggle", name)
	toggle.typeRule = booleanTypeRule
	toggle.input = booleanInput

	return toggle
}

// Default sets whether the toggle starts on when the form has no value: a
// bool, a callback that works it out from ctx, or an [Expression] the server
// works out.
func (t *Toggle) Default[V flagSetting](value V) *Toggle {
	t.value = NewProp[bool](value)

	return t
}

// Inline sets whether the label sits beside the switch, true until it's set,
// or above it: a bool, a callback that works it out from ctx, or an
// [Expression] the browser follows. [FieldBase.InlineLabel] takes
// precedence.
func (t *Toggle) Inline[V flagSetting](inline V) *Toggle {
	t.inline = NewProp[bool](inline)

	return t
}

// OnIcon shows an icon in the switch while it's on, such as a Heroicon
// constant. An empty name shows none.
func (t *Toggle) OnIcon[V textSetting](icon V) *Toggle {
	t.onIcon = NewProp[string](icon)

	return t
}

// OffIcon shows an icon in the switch while it's off, and takes what
// [Toggle.OnIcon] takes.
func (t *Toggle) OffIcon[V textSetting](icon V) *Toggle {
	t.offIcon = NewProp[string](icon)

	return t
}

// OnColor sets the switch's color while it's on, [ColorPrimary] by default.
func (t *Toggle) OnColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) *Toggle {
	t.onColor = NewProp[Color](color)

	return t
}

// OffColor sets the switch's color while it's off. Until it's set, the
// switch is a light neutral.
func (t *Toggle) OffColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) *Toggle {
	t.offColor = NewProp[Color](color)

	return t
}

// Accepted sets whether the toggle must be on, such as to accept terms, with
// Laravel's accepted rule and message: a bool, a callback that works it out
// from ctx when the form validates, or an [Expression].
func (t *Toggle) Accepted[V flagSetting](accepted V) *Toggle {
	t.setRuleWhen(&t.acceptedRule, rule.Accepted, NewProp[bool](accepted))

	return t
}

// Declined sets whether the toggle must be off, with Laravel's declined rule
// and message, as [Toggle.Accepted] takes it.
func (t *Toggle) Declined[V flagSetting](declined V) *Toggle {
	t.setRuleWhen(&t.declinedRule, rule.Declined, NewProp[bool](declined))

	return t
}

// FixIndistinctState sets whether turning the toggle on in a repeater item
// turns it off in the repeater's other items: a bool, or a callback that
// works it out from ctx. While it holds, it also makes the toggle
// [FieldBase.Distinct] and [FieldBase.Live].
func (t *Toggle) FixIndistinctState[V bool | func(ctx *Context) (bool, error)](condition V) *Toggle {
	setFixIndistinctState(&t.FieldBase, &t.fixIndistinctState, NewProp[bool](condition))

	return t.Live(condition)
}

// LocalItemSupport lets new repeater items render the toggle in the browser
// while none of its settings needs a callback.
func (t *Toggle) LocalItemSupport() LocalItemSupport {
	if HasCallbacks(t.inline, t.onIcon, t.offIcon, t.onColor, t.offColor) {
		return LocalItemSupport{}
	}
	_, fixedDefault := t.value.Value()

	return LocalItemSupport{Component: t, FixedDefault: fixedDefault}
}

// DefaultState returns whether Default turns the toggle on.
func (t *Toggle) DefaultState(ctx *Context) (any, error) {
	return t.value.Resolve(ctx)
}

// BrowserState turns the toggle on for a loaded value unless it's blank,
// false, 0, "0" or the text "false" in any case, otherwise as PHP's boolval
// reads it.
func (t *Toggle) BrowserState(_ *Context, value any) (any, error) {
	return loadedBoolean(value), nil
}

// SubmittedState converts a value that Laravel's boolean rule accepts, or a
// blank one, to true or false, and leaves anything else to fail validation.
func (t *Toggle) SubmittedState(_ *Context, value any) (any, error) {
	return submittedBoolean(value), nil
}

// colorOrNull returns color, or nil when it's unset.
func colorOrNull(color Color) any {
	if color == "" {
		return nil
	}

	return color
}

// Props returns where the label sits and the switch's icons and colors.
func (t *Toggle) Props(_ *Context, field ResolvedField) (any, error) {
	props := map[string]any{
		"inline":   t.inline,
		"onIcon":   MapProp(t.onIcon, wire.TextOrNull),
		"offIcon":  MapProp(t.offIcon, wire.TextOrNull),
		"onColor":  t.onColor,
		"offColor": MapProp(t.offColor, colorOrNull),
	}
	if field.fixedInlineLabel {
		props["inline"] = false
	}

	return props, nil
}

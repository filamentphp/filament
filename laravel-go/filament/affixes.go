package filament

import (
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/slots"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Affixes holds the text and icons shown before and after a field's input.
// A field embeds it with itself as Self, so the setters return the field.
type Affixes[Self any] struct {
	self                             Self
	prefix, suffix                   Prop[string]
	prefixIcon, suffixIcon           Prop[string]
	prefixIconColor, suffixIconColor Prop[Color]
	inlinePrefix, inlineSuffix       Prop[bool]
}

// NewAffixes returns affixes whose setters return self.
func NewAffixes[Self any](self Self) Affixes[Self] {
	return Affixes[Self]{
		self:            self,
		prefixIconColor: NewProp[Color](ColorGray),
		suffixIconColor: NewProp[Color](ColorGray),
	}
}

// Prefix shows text before the input, such as https://, without adding it
// to the value: a string, a callback or an [Expression] the browser
// follows. An empty text shows none.
func (a *Affixes[Self]) Prefix[V string | func(ctx *Context) (string, error) | Expression[string]](label V) Self {
	a.prefix = NewProp[string](label)

	return a.self
}

// Suffix shows text after the input, such as a unit, and takes what Prefix
// takes.
func (a *Affixes[Self]) Suffix[V string | func(ctx *Context) (string, error) | Expression[string]](label V) Self {
	a.suffix = NewProp[string](label)

	return a.self
}

// PrefixAction adds an action before the input.
func (a *Affixes[Self]) PrefixAction(action ActionGroupItem) Self {
	return a.PrefixActions([]ActionGroupItem{action})
}

// PrefixActions adds actions after any earlier prefix actions.
func (a *Affixes[Self]) PrefixActions[V []ActionGroupItem | func(ctx *Context) ([]ActionGroupItem, error)](actions V) Self {
	return a.addActions("prefixActions", actions)
}

// SuffixAction adds an action after the input.
func (a *Affixes[Self]) SuffixAction(action ActionGroupItem) Self {
	return a.SuffixActions([]ActionGroupItem{action})
}

// SuffixActions adds actions after any earlier suffix actions.
func (a *Affixes[Self]) SuffixActions[V []ActionGroupItem | func(ctx *Context) ([]ActionGroupItem, error)](actions V) Self {
	return a.addActions("suffixActions", actions)
}

func (a *Affixes[Self]) addActions[V []ActionGroupItem | func(ctx *Context) ([]ActionGroupItem, error)](name string, actions V) Self {
	setting := NewProp[[]ActionGroupItem](actions)
	if fixed, ok := any(actions).([]ActionGroupItem); ok {
		setting = NewProp[[]ActionGroupItem](slices.Clone(fixed))
	}
	slots.AddActions(a.self, name, setting)

	return a.self
}

// InlinePrefix shows the prefix inside the input, without a divider.
func (a *Affixes[Self]) InlinePrefix[V bool | func(ctx *Context) (bool, error) | Expression[bool]](isInline V) Self {
	a.inlinePrefix = NewProp[bool](isInline)

	return a.self
}

// InlineSuffix shows the suffix inside the input, without a divider.
func (a *Affixes[Self]) InlineSuffix[V bool | func(ctx *Context) (bool, error) | Expression[bool]](isInline V) Self {
	a.inlineSuffix = NewProp[bool](isInline)

	return a.self
}

// PrefixIcon shows an icon before the input, such as a Heroicon constant. An
// empty name shows none.
func (a *Affixes[Self]) PrefixIcon[V string | func(ctx *Context) (string, error) | Expression[string]](icon V) Self {
	a.prefixIcon = NewProp[string](icon)

	return a.self
}

// SuffixIcon shows an icon after the input, and takes what PrefixIcon takes.
func (a *Affixes[Self]) SuffixIcon[V string | func(ctx *Context) (string, error) | Expression[string]](icon V) Self {
	a.suffixIcon = NewProp[string](icon)

	return a.self
}

// PrefixIconColor sets the prefix icon's color, [ColorGray] by default.
func (a *Affixes[Self]) PrefixIconColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) Self {
	a.prefixIconColor = NewProp[Color](color)

	return a.self
}

// SuffixIconColor sets the suffix icon's color, [ColorGray] by default.
func (a *Affixes[Self]) SuffixIconColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) Self {
	a.suffixIconColor = NewProp[Color](color)

	return a.self
}

// AffixProps returns the affix props, which a field adds to its own.
func (a *Affixes[Self]) AffixProps() map[string]any {
	return map[string]any{
		"prefix":          MapProp(a.prefix, wire.TextOrNull),
		"suffix":          MapProp(a.suffix, wire.TextOrNull),
		"prefixIcon":      MapProp(a.prefixIcon, wire.TextOrNull),
		"suffixIcon":      MapProp(a.suffixIcon, wire.TextOrNull),
		"prefixIconColor": a.prefixIconColor,
		"suffixIconColor": a.suffixIconColor,
		"inlinePrefix":    a.inlinePrefix,
		"inlineSuffix":    a.inlineSuffix,
	}
}

// HasAffixCallbacks reports whether any affix setting is a callback, which
// keeps a repeater from adding items in the browser.
func (a *Affixes[Self]) HasAffixCallbacks() bool {
	return HasCallbacks(a.prefix, a.suffix, a.prefixIcon, a.suffixIcon,
		a.prefixIconColor, a.suffixIconColor, a.inlinePrefix, a.inlineSuffix)
}

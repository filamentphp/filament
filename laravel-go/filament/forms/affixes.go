package forms

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Affixes holds the text and icons shown before and after a field's input.
// A field embeds it with itself as Self, so the setters return the field.
type Affixes[Self any] struct {
	self                             Self
	prefix, suffix                   filament.Prop[string]
	prefixIcon, suffixIcon           filament.Prop[string]
	prefixIconColor, suffixIconColor filament.Prop[filament.Color]
	inlinePrefix, inlineSuffix       filament.Prop[bool]
}

// NewAffixes returns affixes whose setters return self.
func NewAffixes[Self any](self Self) Affixes[Self] {
	return Affixes[Self]{
		self:            self,
		prefixIconColor: filament.NewProp[filament.Color](filament.ColorGray),
		suffixIconColor: filament.NewProp[filament.Color](filament.ColorGray),
	}
}

// Prefix shows text before the input, such as https://, without adding it
// to the value: a string, a callback or an [filament.Expression] the browser
// follows. An empty text shows none.
func (a *Affixes[Self]) Prefix[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) Self {
	a.prefix = filament.NewProp[string](label)

	return a.self
}

// Suffix shows text after the input, such as a unit, and takes what Prefix
// takes.
func (a *Affixes[Self]) Suffix[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) Self {
	a.suffix = filament.NewProp[string](label)

	return a.self
}

// InlinePrefix shows the prefix inside the input, without a divider.
func (a *Affixes[Self]) InlinePrefix[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](isInline V) Self {
	a.inlinePrefix = filament.NewProp[bool](isInline)

	return a.self
}

// InlineSuffix shows the suffix inside the input, without a divider.
func (a *Affixes[Self]) InlineSuffix[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](isInline V) Self {
	a.inlineSuffix = filament.NewProp[bool](isInline)

	return a.self
}

// PrefixIcon shows an icon before the input, such as a Heroicon constant. An
// empty name shows none.
func (a *Affixes[Self]) PrefixIcon[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](icon V) Self {
	a.prefixIcon = filament.NewProp[string](icon)

	return a.self
}

// SuffixIcon shows an icon after the input, and takes what PrefixIcon takes.
func (a *Affixes[Self]) SuffixIcon[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](icon V) Self {
	a.suffixIcon = filament.NewProp[string](icon)

	return a.self
}

// PrefixIconColor sets the prefix icon's color, [filament.ColorGray] by default.
func (a *Affixes[Self]) PrefixIconColor[V filament.Color | func(ctx *filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) Self {
	a.prefixIconColor = filament.NewProp[filament.Color](color)

	return a.self
}

// SuffixIconColor sets the suffix icon's color, [filament.ColorGray] by default.
func (a *Affixes[Self]) SuffixIconColor[V filament.Color | func(ctx *filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) Self {
	a.suffixIconColor = filament.NewProp[filament.Color](color)

	return a.self
}

// AffixProps returns the affix props, which a field adds to its own.
func (a *Affixes[Self]) AffixProps() map[string]any {
	return map[string]any{
		"prefix":          filament.MapProp(a.prefix, wire.TextOrNull),
		"suffix":          filament.MapProp(a.suffix, wire.TextOrNull),
		"prefixIcon":      filament.MapProp(a.prefixIcon, wire.TextOrNull),
		"suffixIcon":      filament.MapProp(a.suffixIcon, wire.TextOrNull),
		"prefixIconColor": a.prefixIconColor,
		"suffixIconColor": a.suffixIconColor,
		"inlinePrefix":    a.inlinePrefix,
		"inlineSuffix":    a.inlineSuffix,
	}
}

// HasAffixCallbacks reports whether any affix setting is a callback, which
// keeps a repeater from adding items in the browser.
func (a *Affixes[Self]) HasAffixCallbacks() bool {
	return filament.HasCallbacks(a.prefix, a.suffix, a.prefixIcon, a.suffixIcon,
		a.prefixIconColor, a.suffixIconColor, a.inlinePrefix, a.inlineSuffix)
}

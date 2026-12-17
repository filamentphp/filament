package schemas

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/slots"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// EmptyState explains why a schema has no content and what the user can do next.
type EmptyState struct {
	filament.ComponentBase[*EmptyState]

	heading      any // filament.Prop[string] or filament.Prop[filament.HTMLString]
	description  any
	headingLevel filament.Prop[HeadingLevel]
	icon         filament.Prop[string]
	iconColor    filament.Prop[filament.Color]
	iconSize     filament.Prop[filament.IconSize]
	compact      filament.Prop[bool]
	contained    filament.Prop[bool]
}

// NewEmptyState returns an empty state with the given [EmptyState.Heading].
func NewEmptyState[V filament.TextContent](heading V) *EmptyState {
	state := &EmptyState{
		heading:      filament.TextContentProp(heading),
		headingLevel: filament.NewProp[HeadingLevel](HeadingLevelH2),
		contained:    filament.NewProp[bool](true),
	}
	state.ComponentBase = filament.NewLeafComponentBase(state, "empty-state", "footer")

	return state
}

// Heading sets plain text, a [filament.HTMLString], a callback returning either
// from ctx, or a string expression the browser follows.
func (e *EmptyState) Heading[V filament.TextContent](heading V) *EmptyState {
	e.heading = filament.TextContentProp(heading)

	return e
}

// Description sets the text below the heading, as Heading takes it. Empty text clears it.
func (e *EmptyState) Description[V filament.TextContent](description V) *EmptyState {
	e.description = filament.TextContentProp(description)
	if text, ok := e.description.(filament.Prop[string]); ok {
		e.description = filament.MapProp(text, wire.TextOrNull)
	}

	return e
}

// HeadingLevel sets the semantic heading level without changing its appearance.
// Defaults to HeadingLevelH2.
func (e *EmptyState) HeadingLevel[V HeadingLevel | func(ctx *filament.Context) (HeadingLevel, error) | filament.Expression[HeadingLevel]](level V) *EmptyState {
	e.headingLevel = filament.NewProp[HeadingLevel](level)

	return e
}

// Icon sets an icon name, such as a [filament.Heroicon] constant. An empty name clears it.
func (e *EmptyState) Icon[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](icon V) *EmptyState {
	e.icon = filament.NewProp[string](icon)

	return e
}

// IconColor sets the icon's color. Defaults to the primary color.
func (e *EmptyState) IconColor[V filament.Color | func(ctx *filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *EmptyState {
	e.iconColor = filament.NewProp[filament.Color](color)

	return e
}

// IconSize sets the icon's size to [filament.IconSizeSmall], [filament.IconSizeMedium]
// or the default [filament.IconSizeLarge]. Rendering fails for another size.
func (e *EmptyState) IconSize[V filament.IconSize | func(ctx *filament.Context) (filament.IconSize, error) | filament.Expression[filament.IconSize]](size V) *EmptyState {
	e.iconSize = filament.NewProp[filament.IconSize](size)

	return e
}

// Compact places the icon beside the text and reduces the padding. Defaults to false.
func (e *EmptyState) Compact[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](compact V) *EmptyState {
	e.compact = filament.NewProp[bool](compact)

	return e
}

// Contained draws the empty state as a card. Defaults to true.
func (e *EmptyState) Contained[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](contained V) *EmptyState {
	e.contained = filament.NewProp[bool](contained)

	return e
}

// Footer sets the actions or other schema content below the description.
func (e *EmptyState) Footer[V filament.SlotContent](content V) *EmptyState {
	return e.Slot("footer", content)
}

// WithoutFooter removes the footer.
func (e *EmptyState) WithoutFooter() *EmptyState {
	slots.Without(e, "footer")

	return e
}

// Node returns the empty state's type.
func (e *EmptyState) Node() filament.Node {
	return filament.Node{Type: "empty-state"}
}

// Render returns the empty state for the request and the form's state in ctx.
func (e *EmptyState) Render(ctx *filament.Context) (filament.Node, error) {
	props := map[string]any{"heading": e.heading, "description": e.description}

	if level, isFixed := e.headingLevel.Value(); !isFixed || level != HeadingLevelH2 {
		prop, err := filament.HeadingLevelProp(ctx, e.headingLevel, "empty state")
		if err != nil {
			return filament.Node{}, err
		}
		props["headingLevel"] = prop
	}
	if icon, isFixed := e.icon.Value(); !isFixed || icon != "" {
		props["icon"] = filament.MapProp(e.icon, wire.TextOrNull)
	}
	if color, isFixed := e.iconColor.Value(); !isFixed || color != "" {
		prop, err := filament.ColorProp(ctx, e.iconColor, "empty state icon")
		if err != nil {
			return filament.Node{}, err
		}
		props["iconColor"] = prop
	}
	if size, isFixed := e.iconSize.Value(); !isFixed || size != "" {
		prop, err := filament.IconSizeProp(ctx, e.iconSize, "empty state", filament.IconSizeSmall, filament.IconSizeMedium, filament.IconSizeLarge)
		if err != nil {
			return filament.Node{}, err
		}
		props["iconSize"] = prop
	}
	if compact, isFixed := e.compact.Value(); !isFixed || compact {
		props["compact"] = e.compact
	}
	if contained, isFixed := e.contained.Value(); !isFixed || !contained {
		props["contained"] = e.contained
	}

	return filament.Node{Type: "empty-state", Props: props}, nil
}

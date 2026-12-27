package filament

import "github.com/filamentphp/filament-laravel-go/internal/wire"

// EmptyState explains why a schema has no content and what the user can do next.
type EmptyState struct {
	ComponentBase[*EmptyState]

	heading      any // Prop[string] or Prop[HTMLString]
	description  any
	headingLevel Prop[HeadingLevel]
	icon         Prop[string]
	iconColor    Prop[Color]
	iconSize     Prop[IconSize]
	compact      Prop[bool]
	contained    Prop[bool]
}

// NewEmptyState returns an empty state with the given [EmptyState.Heading].
func NewEmptyState[V TextContent](heading V) *EmptyState {
	state := &EmptyState{
		heading:      TextContentProp(heading),
		headingLevel: NewProp[HeadingLevel](HeadingLevelH2),
		contained:    NewProp[bool](true),
	}
	state.ComponentBase = NewLeafComponentBase(state, "empty-state", "footer")

	return state
}

// Heading sets plain text, a [HTMLString], a callback returning either
// from ctx, or a string expression the browser follows.
func (e *EmptyState) Heading[V TextContent](heading V) *EmptyState {
	e.heading = TextContentProp(heading)

	return e
}

// Description sets the text below the heading, as Heading takes it. Empty text clears it.
func (e *EmptyState) Description[V TextContent](description V) *EmptyState {
	e.description = TextContentProp(description)
	if text, ok := e.description.(Prop[string]); ok {
		e.description = MapProp(text, wire.TextOrNull)
	}

	return e
}

// HeadingLevel sets the semantic heading level without changing its appearance.
// Defaults to HeadingLevelH2.
func (e *EmptyState) HeadingLevel[V HeadingLevel | func(ctx *Context) (HeadingLevel, error) | Expression[HeadingLevel]](level V) *EmptyState {
	e.headingLevel = NewProp[HeadingLevel](level)

	return e
}

// Icon sets an icon name, such as [HeroiconOutlinedFolderOpen]. An empty name clears it.
func (e *EmptyState) Icon[V string | func(ctx *Context) (string, error) | Expression[string]](icon V) *EmptyState {
	e.icon = NewProp[string](icon)

	return e
}

// IconColor sets the icon's color. Defaults to the primary color.
func (e *EmptyState) IconColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) *EmptyState {
	e.iconColor = NewProp[Color](color)

	return e
}

// IconSize sets the icon's size to [IconSizeSmall], [IconSizeMedium]
// or the default [IconSizeLarge]. Rendering fails for another size.
func (e *EmptyState) IconSize[V IconSize | func(ctx *Context) (IconSize, error) | Expression[IconSize]](size V) *EmptyState {
	e.iconSize = NewProp[IconSize](size)

	return e
}

// Compact places the icon beside the text and reduces the padding. Defaults to false.
func (e *EmptyState) Compact[V bool | func(ctx *Context) (bool, error) | Expression[bool]](compact V) *EmptyState {
	e.compact = NewProp[bool](compact)

	return e
}

// Contained draws the empty state as a card. Defaults to true.
func (e *EmptyState) Contained[V bool | func(ctx *Context) (bool, error) | Expression[bool]](contained V) *EmptyState {
	e.contained = NewProp[bool](contained)

	return e
}

// Footer sets the actions or other schema content below the description.
func (e *EmptyState) Footer[V SlotContent](content V) *EmptyState {
	return e.Slot("footer", content)
}

// WithoutFooter removes the footer.
func (e *EmptyState) WithoutFooter() *EmptyState {
	e.withoutSlot("footer")

	return e
}

// Node returns the empty state's type.
func (e *EmptyState) Node() Node {
	return Node{Type: "empty-state"}
}

// Render returns the empty state for the request and the form's state in ctx.
func (e *EmptyState) Render(ctx *Context) (Node, error) {
	props := map[string]any{"heading": e.heading, "description": e.description}

	if level, isFixed := e.headingLevel.Value(); !isFixed || level != HeadingLevelH2 {
		prop, err := HeadingLevelProp(ctx, e.headingLevel, "empty state")
		if err != nil {
			return Node{}, err
		}
		props["headingLevel"] = prop
	}
	if icon, isFixed := e.icon.Value(); !isFixed || icon != "" {
		props["icon"] = MapProp(e.icon, wire.TextOrNull)
	}
	if color, isFixed := e.iconColor.Value(); !isFixed || color != "" {
		prop, err := ColorProp(ctx, e.iconColor, "empty state icon")
		if err != nil {
			return Node{}, err
		}
		props["iconColor"] = prop
	}
	if size, isFixed := e.iconSize.Value(); !isFixed || size != "" {
		prop, err := IconSizeProp(ctx, e.iconSize, "empty state", IconSizeSmall, IconSizeMedium, IconSizeLarge)
		if err != nil {
			return Node{}, err
		}
		props["iconSize"] = prop
	}
	if compact, isFixed := e.compact.Value(); !isFixed || compact {
		props["compact"] = e.compact
	}
	if contained, isFixed := e.contained.Value(); !isFixed || !contained {
		props["contained"] = e.contained
	}

	return Node{Type: "empty-state", Props: props}, nil
}

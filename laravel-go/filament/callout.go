package filament

import (
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Callout highlights instructions or feedback alongside the content they concern.
type Callout struct {
	ComponentBase[*Callout]

	heading                any // Prop[string] or Prop[HTMLString]
	description            any
	headingLevel           Prop[HeadingLevel]
	status                 Prop[string]
	hasStatus              bool
	color                  Prop[Color]
	withoutColor           bool
	icon                   Prop[string]
	iconColor              Prop[Color]
	iconSize               Prop[IconSize]
	footerActions          []Prop[[]ActionGroupItem]
	footerActionsAlignment Prop[Alignment]
	controlActions         []Prop[[]ActionGroupItem]
}

// NewCallout returns a callout with the given [Callout.Heading]. Empty text omits it.
func NewCallout[V TextContent](heading V) *Callout {
	callout := &Callout{heading: calloutText(heading), headingLevel: NewProp[HeadingLevel](HeadingLevelH2)}
	callout.ComponentBase = NewLeafComponentBase(callout, "callout", "footer", "controls")

	return callout
}

// Heading sets plain text, a [HTMLString], a callback returning either
// from ctx, or a string expression the browser follows.
func (c *Callout) Heading[V TextContent](heading V) *Callout {
	c.heading = calloutText(heading)

	return c
}

// HeadingLevel sets the semantic heading level without changing its appearance.
// Defaults to HeadingLevelH2.
func (c *Callout) HeadingLevel[V HeadingLevel | func(ctx *Context) (HeadingLevel, error) | Expression[HeadingLevel]](level V) *Callout {
	c.headingLevel = NewProp[HeadingLevel](level)

	return c
}

// Description sets the text below the heading, as Heading takes it.
func (c *Callout) Description[V TextContent](description V) *Callout {
	c.description = calloutText(description)

	return c
}

// Status sets the status that supplies the default color and icon. Empty text clears it.
func (c *Callout) Status[V string | func(ctx *Context) (string, error) | Expression[string]](status V) *Callout {
	c.status = NewProp[string](status)
	c.hasStatus = true

	return c
}

// Danger sets the danger status.
func (c *Callout) Danger() *Callout { return c.Status("danger") }

// Info sets the info status.
func (c *Callout) Info() *Callout { return c.Status("info") }

// Success sets the success status.
func (c *Callout) Success() *Callout { return c.Status("success") }

// Warning sets the warning status.
func (c *Callout) Warning() *Callout { return c.Status("warning") }

// Color overrides the status's background color.
func (c *Callout) Color[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) *Callout {
	c.color = NewProp[Color](color)
	c.withoutColor = false

	return c
}

// WithoutColor removes the background tint without changing the status or icon.
func (c *Callout) WithoutColor() *Callout {
	c.color = Prop[Color]{}
	c.withoutColor = true

	return c
}

// Icon overrides the status icon with an icon name, such as [HeroiconOutlinedLightBulb].
func (c *Callout) Icon[V string | func(ctx *Context) (string, error) | Expression[string]](icon V) *Callout {
	c.icon = NewProp[string](icon)

	return c
}

// IconColor overrides the icon color, which defaults to the status or the callout color.
func (c *Callout) IconColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) *Callout {
	c.iconColor = NewProp[Color](color)

	return c
}

// IconSize sets the icon size to [IconSizeSmall], [IconSizeMedium] or the default [IconSizeLarge].
func (c *Callout) IconSize[V IconSize | func(ctx *Context) (IconSize, error) | Expression[IconSize]](size V) *Callout {
	c.iconSize = NewProp[IconSize](size)

	return c
}

// Actions adds actions to the footer, like FooterActions.
func (c *Callout) Actions[V []ActionGroupItem | func(ctx *Context) ([]ActionGroupItem, error)](actions V) *Callout {
	return c.FooterActions(actions)
}

// FooterActions appends actions to the default footer.
func (c *Callout) FooterActions[V []ActionGroupItem | func(ctx *Context) ([]ActionGroupItem, error)](actions V) *Callout {
	c.footerActions = append(c.footerActions, actionsSetting(actions))

	return c
}

// FooterActionsAlignment aligns the default footer actions. Defaults to [AlignmentStart].
func (c *Callout) FooterActionsAlignment[V Alignment | func(ctx *Context) (Alignment, error) | Expression[Alignment]](alignment V) *Callout {
	c.footerActionsAlignment = NewProp[Alignment](alignment)

	return c
}

// ControlActions appends actions to the default controls in the top corner.
func (c *Callout) ControlActions[V []ActionGroupItem | func(ctx *Context) ([]ActionGroupItem, error)](actions V) *Callout {
	c.controlActions = append(c.controlActions, actionsSetting(actions))

	return c
}

// Footer replaces the default footer with other schema content.
func (c *Callout) Footer[V SlotContent](content V) *Callout {
	c.footerActions = nil

	return c.Slot("footer", content)
}

// WithoutFooter removes the footer, including its actions.
func (c *Callout) WithoutFooter() *Callout {
	c.footerActions = nil
	c.withoutSlot("footer")

	return c
}

// Controls replaces the default controls with other schema content.
func (c *Callout) Controls[V SlotContent](content V) *Callout {
	c.controlActions = nil

	return c.Slot("controls", content)
}

// WithoutControls removes the controls, including their actions.
func (c *Callout) WithoutControls() *Callout {
	c.controlActions = nil
	c.withoutSlot("controls")

	return c
}

// Slot sets the footer or controls and supplies their default action triggers.
func (c *Callout) Slot[V SlotContent](name string, content V) *Callout {
	c.ComponentBase.Slot(name, content)
	for _, child := range c.slots {
		if child.name == name {
			calloutTriggers(child)
		}
	}

	return c
}

// Node returns the callout's type.
func (c *Callout) Node() Node { return Node{Type: "callout"} }

// Render returns the callout for the request and the form's state in ctx.
func (c *Callout) Render(ctx *Context) (Node, error) {
	props := map[string]any{"heading": c.heading, "description": c.description}
	if level, isFixed := c.headingLevel.Value(); !isFixed || level != HeadingLevelH2 {
		prop, err := HeadingLevelProp(ctx, c.headingLevel, "callout")
		if err != nil {
			return Node{}, err
		}
		props["headingLevel"] = prop
	}
	if c.hasStatus {
		props["status"] = MapProp(c.status, wire.TextOrNull)
	}
	if c.withoutColor {
		props["color"] = nil
	} else if color, isFixed := c.color.Value(); !isFixed || color != "" {
		prop, err := ColorProp(ctx, c.color, "callout")
		if err != nil {
			return Node{}, err
		}
		props["color"] = prop
	}
	if icon, isFixed := c.icon.Value(); !isFixed || icon != "" {
		props["icon"] = MapProp(c.icon, wire.TextOrNull)
	}
	if color, isFixed := c.iconColor.Value(); !isFixed || color != "" {
		prop, err := ColorProp(ctx, c.iconColor, "callout icon")
		if err != nil {
			return Node{}, err
		}
		props["iconColor"] = prop
	}
	if size, isFixed := c.iconSize.Value(); !isFixed || size != "" {
		prop, err := IconSizeProp(ctx, c.iconSize, "callout", IconSizeSmall, IconSizeMedium, IconSizeLarge)
		if err != nil {
			return Node{}, err
		}
		props["iconSize"] = prop
	}

	return Node{Type: "callout", Props: props}, nil
}

func (c *Callout) ownedSlots() []*slot {
	var slots []*slot
	for _, position := range []struct {
		name      string
		actions   []Prop[[]ActionGroupItem]
		alignment Prop[Alignment]
	}{
		{"footer", c.footerActions, c.footerActionsAlignment},
		{"controls", c.controlActions, fixed(AlignmentStart)},
	} {
		name := position.name
		if len(position.actions) == 0 || slices.ContainsFunc(c.slots, func(child *slot) bool { return child.name == name }) {
			continue
		}

		child := actionsSlot(name, "", position.actions).Key(name).StatePath(name)
		child.schema = alignedActions(child.schema, position.alignment)
		calloutTriggers(child)
		slots = append(slots, child)
	}

	return slots
}

func calloutTriggers(child *slot) {
	if child.name == "controls" {
		child.defaultTriggers((&Button{}).Size(SizeSmall), (&IconButton{}).Size(SizeSmall))
	} else {
		child.smallTriggers()
	}
}

func alignedActions(actions Prop[*Schema], alignment Prop[Alignment]) Prop[*Schema] {
	align := func(schema *Schema, alignment Alignment) *Schema {
		switch alignment {
		case AlignmentEnd, AlignmentRight:
			return End(schema)
		case AlignmentCenter:
			return Center(schema)
		case AlignmentBetween, AlignmentJustify:
			return Between(schema)
		default:
			return Start(schema)
		}
	}
	if !actions.dynamic() && !alignment.dynamic() {
		return fixed(align(actions.value, alignment.value))
	}

	return Prop[*Schema]{using: func(ctx *Context) (*Schema, error) {
		schema, err := actions.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		resolved, err := alignment.Resolve(ctx)
		if err != nil {
			return nil, err
		}

		return align(schema, resolved), nil
	}}
}

func calloutText[V TextContent](content V) any {
	prop := TextContentProp(content)
	if text, ok := prop.(Prop[string]); ok {
		return MapProp(text, wire.TextOrNull)
	}

	return prop
}

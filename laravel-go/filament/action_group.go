package filament

import "github.com/filamentphp/filament-laravel-go/internal/wire"

// ActionGroupBase namespaces a schema of actions and nested action groups.
type ActionGroupBase[Self any] struct {
	ComponentBase[Self]
	label      Prop[string]
	color      *Prop[Color]
	options    actionOptions
	parentForm *string
}

// NewActionGroupBase uses the local key as the source of the default label.
func NewActionGroupBase[Self any](self Self, key string) ActionGroupBase[Self] {
	group := ActionGroupBase[Self]{ComponentBase: NewComponentBase(self), label: fixed(defaultLabel(key))}
	group.key = key

	return group
}

func (g *ActionGroupBase[Self]) actionGroup() {}

// Actions sets the group's actions and nested action groups, with the same
// inputs as Schema.
func (g *ActionGroupBase[Self]) Actions[V []Component | *Schema | func(ctx *Context) ([]Component, error) | func(ctx *Context) (*Schema, error)](actions V) Self {
	return g.Schema(actions)
}

// Label names the group or its dropdown trigger.
func (g *ActionGroupBase[Self]) Label[V textSetting](label V) Self {
	g.label = NewProp[string](label)
	return g.self
}

// Icon adds an icon to the dropdown trigger.
func (g *ActionGroupBase[Self]) Icon[V textSetting](icon V) Self {
	g.options.set("icon", MapProp(NewProp[string](icon), wire.TextOrNull))
	return g.self
}

// Color sets the group color.
func (g *ActionGroupBase[Self]) Color[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) Self {
	g.color = new(NewProp[Color](color))
	return g.self
}

// WithoutColor clears the configured color.
func (g *ActionGroupBase[Self]) WithoutColor() Self { g.color = nil; return g.self }

// ButtonGroup shows adjacent buttons instead of a dropdown.
func (g *ActionGroupBase[Self]) ButtonGroup[V flagSetting](grouped V) Self {
	g.options.set("buttonGroup", NewProp[bool](grouped))
	return g.self
}

// ParentForm selects a local form for the whole modal footer group. Pass
// false to opt out or true to inherit the primary form again.
func (g *ActionGroupBase[Self]) ParentForm[V bool | string](target V) Self {
	g.parentForm = parentFormTarget(target)
	return g.self
}

// Node selects the action group renderer.
func (g *ActionGroupBase[Self]) Node() Node { return Node{Type: "action-group"} }

// Render prepares group settings independently of the child actions.
func (g *ActionGroupBase[Self]) Render(ctx *Context) (Node, error) {
	props := g.options.props(ctx, g.label, g.disabled)
	if g.color != nil {
		color, err := ColorProp(ctx, *g.color, "action group")
		if err != nil {
			return Node{}, err
		}
		props["color"] = color
	}

	return Node{Type: "action-group", Props: props}, nil
}

func (g *ActionGroupBase[Self]) footerForm(primary string) string {
	if g.parentForm != nil {
		return *g.parentForm
	}

	return primary
}

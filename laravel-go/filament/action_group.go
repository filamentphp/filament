package filament

// ActionGroup namespaces a schema of actions and nested action groups.
type ActionGroup struct {
	ComponentBase[*ActionGroup]
	label      Prop[string]
	color      *Prop[Color]
	options    actionOptions
	parentForm *string
}

// NewActionGroup uses the required local key as the source of the default label.
func NewActionGroup(key string) *ActionGroup {
	group := &ActionGroup{label: fixed(defaultLabel(key))}
	group.ComponentBase = NewComponentBase(group)

	return group.Key(key)
}

// Label names the group or its dropdown trigger.
func (g *ActionGroup) Label[V textSetting](label V) *ActionGroup {
	g.label = NewProp[string](label)
	return g
}

// Icon adds an icon to the dropdown trigger.
func (g *ActionGroup) Icon[V textSetting](icon V) *ActionGroup {
	g.options.set("icon", MapProp(NewProp[string](icon), textOrNull))
	return g
}

// Color sets the group color.
func (g *ActionGroup) Color[V Color | func(*Context) (Color, error) | Expression[Color]](color V) *ActionGroup {
	g.color = new(NewProp[Color](color))
	return g
}

// WithoutColor clears the configured color.
func (g *ActionGroup) WithoutColor() *ActionGroup { g.color = nil; return g }

// ButtonGroup shows adjacent buttons instead of a dropdown.
func (g *ActionGroup) ButtonGroup[V flagSetting](grouped V) *ActionGroup {
	g.options.set("buttonGroup", NewProp[bool](grouped))
	return g
}

// ParentForm selects a local form for the whole modal footer group. Pass
// false to opt out or true to inherit the primary form again.
func (g *ActionGroup) ParentForm[V bool | string](target V) *ActionGroup {
	g.parentForm = parentFormTarget(target)
	return g
}

// Node selects the action group renderer.
func (g *ActionGroup) Node() Node { return Node{Type: "action-group"} }

// Render prepares group settings independently of the child actions.
func (g *ActionGroup) Render(ctx *Context) (Node, error) {
	props := g.options.props(ctx, g.label, g.disabled)
	if g.color != nil {
		color, err := resolveColor(ctx, *g.color, "action group")
		if err != nil {
			return Node{}, err
		}
		props["color"] = color
	}

	return Node{Type: "action-group", Props: props}, nil
}

func (g *ActionGroup) footerForm(primary string) string {
	if g.parentForm != nil {
		return *g.parentForm
	}

	return primary
}

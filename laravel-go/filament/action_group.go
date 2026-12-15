package filament

import (
	"errors"
	"maps"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// ActionGroupBase namespaces a schema of actions and nested action groups.
type ActionGroupBase[Self any] struct {
	ComponentBase[Self]
	ActionTriggerBase[Self]
	label       Prop[string]
	color       *Prop[Color]
	buttonGroup bool
	noDropdown  bool
	dropdown    *Dropdown
	parentForm  *string
	// actions is the setting Actions made, so Validate can tell it from Schema.
	actions Prop[*Schema]
}

// NewActionGroupBase uses the local key as the source of the default label.
func NewActionGroupBase[Self any](self Self, key string) ActionGroupBase[Self] {
	group := ActionGroupBase[Self]{
		ComponentBase: NewComponentBase(self), ActionTriggerBase: ActionTriggerBase[Self]{owner: self},
		label: fixed(defaultLabel(key)),
	}
	group.key = key

	return group
}

func (g *ActionGroupBase[Self]) actionGroup() {}

// Actions sets the group's actions and nested action groups, from a list,
// a schema or a callback. Use it instead of Schema, which Validate rejects.
func (g *ActionGroupBase[Self]) Actions[V []Component | *Schema | func(ctx *Context) ([]Component, error) | func(ctx *Context) (*Schema, error)](actions V) Self {
	g.Schema(actions)
	g.actions = g.schema

	return g.self
}

// Validate rejects inherited layout and state settings and Schema instead of Actions.
func (g *ActionGroupBase[Self]) Validate() error {
	if (g.schema.dynamic() || g.schema.value != nil) &&
		(g.schema.value != g.actions.value || g.schema.dynamic() != g.actions.dynamic()) {
		return errors.New("it sets its actions with Schema; use Actions")
	}

	return g.validateActionSettings()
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
func (g *ActionGroupBase[Self]) ButtonGroup(grouped bool) Self {
	g.buttonGroup = grouped
	return g.self
}

// Dropdown replaces how the dropdown opens, or immediately customizes a copy
// of the current or default dropdown. Returning nil keeps that copy. Either
// shows the dropdown again after WithoutDropdown.
func (g *ActionGroupBase[Self]) Dropdown[V *Dropdown | func(*Dropdown) *Dropdown](dropdown V) Self {
	switch dropdown := any(dropdown).(type) {
	case *Dropdown:
		if dropdown == nil {
			panic("filament: a dropdown cannot be nil; use WithoutDropdown")
		}
		g.dropdown = dropdown
	case func(*Dropdown) *Dropdown:
		current := &Dropdown{}
		if g.dropdown != nil {
			current = g.dropdown.clone()
		}
		if replacement := dropdown(current); replacement != nil {
			current = replacement
		}
		g.dropdown = current
	}
	g.noDropdown = false

	return g.self
}

// WithoutDropdown shows the actions next to each other, or as a section
// between dividers inside a parent dropdown, instead of in a dropdown.
func (g *ActionGroupBase[Self]) WithoutDropdown() Self {
	g.noDropdown = true
	return g.self
}

func (g *ActionGroupBase[Self]) opensMenu() bool { return !g.buttonGroup && !g.noDropdown }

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
	trigger, err := g.resolveTrigger(ctx, true)
	if err != nil {
		return Node{}, err
	}
	props := g.options.props(ctx, g.label, g.disabled)
	maps.Copy(props, triggerProps(trigger))
	if g.buttonGroup {
		props["buttonGroup"] = true
	}
	if g.noDropdown {
		props["dropdown"] = false
	}
	if g.dropdown != nil {
		if err := g.dropdown.props(ctx, props); err != nil {
			return Node{}, err
		}
	}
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

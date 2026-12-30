package forms

import "github.com/filamentphp/filament-laravel-go"

// ToolbarButtonGroup displays named buttons in a dropdown.
type ToolbarButtonGroup struct {
	toolbarItem[*ToolbarButtonGroup]
	buttons filament.Prop[[]string]
	textual filament.Prop[bool]
}

// NewToolbarButtonGroup labels a dropdown, using the active button's icon by default.
func NewToolbarButtonGroup(label string) *ToolbarButtonGroup {
	group := &ToolbarButtonGroup{}
	group.self = group

	return group.Name(label)
}

// Buttons replaces the dropdown's contents.
func (g *ToolbarButtonGroup) Buttons[V []string | func(*filament.Context) ([]string, error)](buttons V) *ToolbarButtonGroup {
	g.buttons = filament.NewProp[[]string](buttons)

	return g
}

// TextualButtons shows a label beside each icon.
func (g *ToolbarButtonGroup) TextualButtons[V bool | func(*filament.Context) (bool, error)](condition V) *ToolbarButtonGroup {
	g.textual = filament.NewProp[bool](condition)

	return g
}

func (g *ToolbarButtonGroup) props(ctx *filament.Context, buttons []string) (map[string]any, error) {
	props, err := g.toolbarItem.props(ctx)
	if err != nil {
		return nil, err
	}
	props["label"], props["buttons"] = g.name, buttons
	textual, err := g.textual.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if textual {
		props["textualButtons"] = true
	}

	return props, nil
}

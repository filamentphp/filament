package schemas

import "github.com/filamentphp/filament-laravel-go"

// Group wraps a schema without adding a heading, border or form.
type Group struct {
	filament.ComponentBase[*Group]
}

// NewGroup takes the same content as [filament.ComponentBase.Schema].
func NewGroup[V filament.SchemaContent](schema V) *Group {
	group := &Group{}
	group.ComponentBase = filament.NewComponentBase(group)

	return group.Schema(schema)
}

// Node returns the group's type.
func (g *Group) Node() filament.Node { return filament.Node{Type: "group"} }

// LocalItemSupport allows groups in local repeater items.
func (g *Group) LocalItemSupport() filament.LocalItemSupport {
	return filament.LocalItemSupport{Component: g}
}

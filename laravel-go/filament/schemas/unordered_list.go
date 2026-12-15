package schemas

import "github.com/filamentphp/filament-laravel-go"

// UnorderedList shows each visible component in its schema as a bulleted item.
type UnorderedList struct {
	filament.ComponentBase[*UnorderedList]

	size *filament.Prop[filament.TextSize]
}

// NewUnorderedList returns a list of these items: strings, which each become
// a [Text], components, or a callback that works the components out from ctx,
// as [filament.ComponentBase.Schema] takes.
func NewUnorderedList[V []string | []filament.Component | *filament.Schema | func(ctx *filament.Context) ([]filament.Component, error) | func(ctx *filament.Context) (*filament.Schema, error)](items V) *UnorderedList {
	list := &UnorderedList{}
	list.ComponentBase = filament.NewComponentBase(list)

	switch items := any(items).(type) {
	case []string:
		components := make([]filament.Component, len(items))
		for index, item := range items {
			components[index] = NewText(item)
		}
		list.Schema(components)
	case []filament.Component:
		list.Schema(items)
	case *filament.Schema:
		list.Schema(items)
	case func(ctx *filament.Context) ([]filament.Component, error):
		list.Schema(items)
	case func(ctx *filament.Context) (*filament.Schema, error):
		list.Schema(items)
	}

	return list
}

// Size sets the bullet size independently of the item content: a size, a callback or an expression.
func (u *UnorderedList) Size[V filament.TextSize | func(ctx *filament.Context) (filament.TextSize, error) | filament.Expression[filament.TextSize]](size V) *UnorderedList {
	setting := filament.NewProp[filament.TextSize](size)
	u.size = &setting

	return u
}

// Node returns the list's type.
func (u *UnorderedList) Node() filament.Node {
	return filament.Node{Type: "unordered-list"}
}

// Render returns the list's bullet size for the current request and form state.
func (u *UnorderedList) Render(ctx *filament.Context) (filament.Node, error) {
	props := map[string]any{"size": nil}
	if u.size != nil {
		size, err := filament.TextSizeProp(ctx, *u.size)
		if err != nil {
			return filament.Node{}, err
		}
		props["size"] = size
	}

	return filament.Node{Type: "unordered-list", Props: props}, nil
}

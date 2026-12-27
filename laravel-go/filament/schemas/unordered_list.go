package schemas

import "github.com/filamentphp/filament-laravel-go"

// UnorderedList shows each visible component in its schema as a bulleted item.
type UnorderedList struct {
	filament.ComponentBase[*UnorderedList]

	size *filament.Prop[filament.TextSize]
}

// NewUnorderedList takes the same items as [filament.ComponentBase.Schema].
// Each string or [filament.HTMLString] becomes a text item.
func NewUnorderedList[V filament.SchemaContent](items V) *UnorderedList {
	list := &UnorderedList{}
	list.ComponentBase = filament.NewComponentBase(list)

	return list.Schema(items)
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

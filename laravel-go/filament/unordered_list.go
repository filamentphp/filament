package filament

// UnorderedList shows each visible component in its schema as a bulleted item.
type UnorderedList struct {
	ComponentBase[*UnorderedList]

	size *Prop[TextSize]
}

// NewUnorderedList returns an empty list. Set its items with Schema.
func NewUnorderedList() *UnorderedList {
	list := &UnorderedList{}
	list.ComponentBase = NewComponentBase(list)

	return list
}

// Size sets the bullet size independently of the item content: a size, a callback or an expression.
func (u *UnorderedList) Size[V TextSize | func(ctx *Context) (TextSize, error) | Expression[TextSize]](size V) *UnorderedList {
	setting := NewProp[TextSize](size)
	u.size = &setting

	return u
}

// Node returns the list's type.
func (u *UnorderedList) Node() Node {
	return Node{Type: "unordered-list"}
}

// Render returns the list's bullet size for the current request and form state.
func (u *UnorderedList) Render(ctx *Context) (Node, error) {
	size, err := resolveTextSize(ctx, u.size)
	if err != nil {
		return Node{}, err
	}

	return Node{Type: "unordered-list", Props: map[string]any{"size": size}}, nil
}

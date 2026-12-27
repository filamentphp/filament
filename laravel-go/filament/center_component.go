package filament

// CenterComponent centers its schema horizontally and vertically in the available space.
type CenterComponent struct {
	ComponentBase[*CenterComponent]
	maxWidth Prop[Width]
}

// NewCenter returns a centered layout without a width limit.
func NewCenter() *CenterComponent {
	center := &CenterComponent{}
	center.ComponentBase = NewComponentBase(center)

	return center
}

// MaxWidth limits the width of the centered schema.
func (c *CenterComponent) MaxWidth[V Width | func(ctx *Context) (Width, error) | Expression[Width]](width V) *CenterComponent {
	c.maxWidth = NewProp[Width](width)

	return c
}

// WithoutMaxWidth removes the width limit.
func (c *CenterComponent) WithoutMaxWidth() *CenterComponent {
	c.maxWidth = Prop[Width]{}

	return c
}

// LocalItemSupport allows widths the browser can resolve for new repeater items.
func (c *CenterComponent) LocalItemSupport() LocalItemSupport {
	if HasCallbacks(c.maxWidth) {
		return LocalItemSupport{}
	}

	return LocalItemSupport{Component: c}
}

// Node returns the layout's type.
func (c *CenterComponent) Node() Node { return Node{Type: "center"} }

// Render returns the width limit for this request and form state.
func (c *CenterComponent) Render(ctx *Context) (Node, error) {
	width, err := OptionalChoiceProp(ctx, c.maxWidth, "", "width", widths...)
	if err != nil {
		return Node{}, err
	}
	node := c.Node()
	node.Props = map[string]any{"maxWidth": width}

	return node, nil
}

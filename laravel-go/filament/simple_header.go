package filament

// SimpleHeader displays a heading with optional brand text and a schema below it.
type SimpleHeader struct {
	ComponentBase[*SimpleHeader]
	heading, logo Prop[string]
}

// NewSimpleHeader returns a header with this heading.
func NewSimpleHeader[V textSetting](heading V) *SimpleHeader {
	header := &SimpleHeader{}
	header.ComponentBase = NewComponentBase(header)

	return header.Heading(heading)
}

// Heading replaces the heading.
func (h *SimpleHeader) Heading[V textSetting](heading V) *SimpleHeader {
	h.heading = NewProp[string](heading)

	return h
}

// Logo sets the brand text above the heading. An empty string removes it.
func (h *SimpleHeader) Logo[V textSetting](logo V) *SimpleHeader {
	h.logo = NewProp[string](logo)

	return h
}

// WithoutLogo removes the brand text above the heading.
func (h *SimpleHeader) WithoutLogo() *SimpleHeader { return h.Logo("") }

// Node returns the header's type.
func (h *SimpleHeader) Node() Node { return Node{Type: "simple-header"} }

// Render returns the heading and optional logo for this request.
func (h *SimpleHeader) Render(ctx *Context) (Node, error) {
	logo, err := h.logo.Resolve(ctx)
	if err != nil {
		return Node{}, err
	}
	node := h.Node()
	node.Props = map[string]any{"heading": h.heading, "logo": OptionalProp(logo, h.logo, "")}

	return node, nil
}

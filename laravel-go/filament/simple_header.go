package filament

// SimpleHeader displays a heading with the panel's logo and a schema below it.
type SimpleHeader struct {
	ComponentBase[*SimpleHeader]
	heading Prop[string]
	logo    Prop[bool]
}

// NewSimpleHeader returns a header with this heading, showing the panel's logo.
func NewSimpleHeader[V textSetting](heading V) *SimpleHeader {
	header := &SimpleHeader{logo: fixed(true)}
	header.ComponentBase = NewComponentBase(header)

	return header.Heading(heading)
}

// Heading replaces the heading.
func (h *SimpleHeader) Heading[V textSetting](heading V) *SimpleHeader {
	h.heading = NewProp[string](heading)

	return h
}

// Logo shows the panel's logo, or its brand name without one, above the
// heading, as by default. Pass false to hide it.
func (h *SimpleHeader) Logo[V flagSetting](condition V) *SimpleHeader {
	h.logo = NewProp[bool](condition)

	return h
}

// Node returns the header's type.
func (h *SimpleHeader) Node() Node { return Node{Type: "simple-header"} }

// Render returns the heading and whether to show the panel's logo.
func (h *SimpleHeader) Render(*Context) (Node, error) {
	node := h.Node()
	node.Props = map[string]any{"heading": h.heading, "logo": h.logo}

	return node, nil
}

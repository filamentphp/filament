package filament

// Node is one component of a schema, as the frontend receives it: the Type
// that selects its React component, that component's Props, and any child
// components.
type Node struct {
	Type   string `json:"type"`
	Props  any    `json:"props"`
	Schema []Node `json:"schema,omitempty"`
}

// Component is anything that can appear in a schema, such as a [Section] or
// [Text]. A custom component returns a [Node] with its own Type.
type Component interface {
	Node() Node
}

func nodes(components []Component) []Node {
	result := make([]Node, 0, len(components))
	for _, component := range components {
		result = append(result, component.Node())
	}

	return result
}

// Section groups components under a heading.
type Section struct {
	heading     string
	description string
	schema      []Component
}

// NewSection returns a section with this heading.
func NewSection(heading string) *Section {
	return &Section{heading: heading}
}

// WithDescription sets the text shown under the heading.
func (s *Section) WithDescription(description string) *Section {
	s.description = description

	return s
}

// WithSchema sets the components inside the section.
func (s *Section) WithSchema(components ...Component) *Section {
	s.schema = components

	return s
}

// Node returns the section as the frontend receives it.
func (s *Section) Node() Node {
	return Node{
		Type: "section",
		Props: struct {
			Heading     string `json:"heading"`
			Description string `json:"description,omitempty"`
		}{s.heading, s.description},
		Schema: nodes(s.schema),
	}
}

// Text shows a paragraph of text.
type Text struct {
	content string
}

// NewText returns text with this content.
func NewText(content string) *Text {
	return &Text{content: content}
}

// Node returns the text as the frontend receives it.
func (t *Text) Node() Node {
	return Node{
		Type: "text",
		Props: struct {
			Content string `json:"content"`
		}{t.content},
	}
}

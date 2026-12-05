package filament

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

func (s *Section) render(sc scope) (Node, error) {
	children, err := renderAll(s.schema, sc)
	if err != nil {
		return Node{}, err
	}

	node := s.Node()
	node.Schema = children

	return node, nil
}

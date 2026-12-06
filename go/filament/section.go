package filament

import "slices"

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
	s.schema = slices.Clone(components)

	return s
}

// Node returns the section as the frontend receives it, without the
// components inside it.
func (s *Section) Node() Node {
	return Node{
		Type: "section",
		Props: struct {
			Heading     string `json:"heading"`
			Description string `json:"description,omitempty"`
		}{s.heading, s.description},
	}
}

// Components returns the components inside the section.
func (s *Section) Components() []Component {
	return s.schema
}

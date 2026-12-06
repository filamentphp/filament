package filament

import "slices"

// Section groups components under a heading.
type Section struct {
	key         string
	statePath   string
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

// WithKey sets the key that addresses the section and nests the keys of the
// components inside it, as a [Callable] component's Key does. A section only
// needs one to be rendered again on its own.
func (s *Section) WithKey(key string) *Section {
	s.key = key

	return s
}

// WithStatePath nests the state of the fields inside the section under path,
// so a `city` field inside a section with WithStatePath("address") has the
// state path `address.city`.
func (s *Section) WithStatePath(path string) *Section {
	s.statePath = path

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

// Key returns the key that [Section.WithKey] sets, or "" for none.
func (s *Section) Key() string { return s.key }

// Methods returns none: a section only has a key.
func (s *Section) Methods() map[string]Method { return nil }

// StatePath returns the path that [Section.WithStatePath] sets, or "" for
// none.
func (s *Section) StatePath() string { return s.statePath }

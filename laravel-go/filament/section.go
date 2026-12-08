package filamentlaravel

// Section groups components under a heading. It embeds [ComponentBase] for
// its key, state path, components, hook and whether it's hidden or disabled.
type Section struct {
	ComponentBase[*Section]

	heading     Prop[string]
	description Prop[string]
}

// NewSection returns a section with this heading.
func NewSection(heading string) *Section {
	section := &Section{heading: fixed(heading)}
	section.ComponentBase = NewComponentBase(section)

	return section
}

// Heading sets the heading: a string, a callback that works it out from
// ctx each time the section renders, or an [Expression] the browser follows as the
// user changes the form.
func (s *Section) Heading[V string | func(ctx *Context) (string, error) | Expression[string]](heading V) *Section {
	s.heading = NewProp[string](heading)

	return s
}

// Description sets the text shown under the heading, as Heading
// takes it. An empty description is left out.
func (s *Section) Description[V string | func(ctx *Context) (string, error) | Expression[string]](description V) *Section {
	s.description = NewProp[string](description)

	return s
}

// Node returns the section's type.
func (s *Section) Node() Node {
	return Node{Type: "section"}
}

// Render returns the section with its heading and description for the
// request and the form's state in ctx.
func (s *Section) Render(*Context) (Node, error) {
	return Node{Type: "section", Props: map[string]any{
		"heading":     s.heading,
		"description": MapProp(s.description, textOrNull),
	}}, nil
}

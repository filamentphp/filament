package filament

// Section groups components under a heading. It embeds [ComponentBase] for
// its key, state path, components, hook and whether it's hidden or disabled.
type Section struct {
	ComponentBase[*Section]

	heading     prop[string]
	description prop[string]
}

// NewSection returns a section with this heading.
func NewSection(heading string) *Section {
	section := &Section{heading: fixed(heading)}
	section.ComponentBase = NewComponentBase(section)

	return section
}

// Heading sets the heading: a string, a callback that works it out from
// ctx each time the section renders, or an [Expr] the browser follows as the
// user changes the form.
func (s *Section) Heading[V string | func(ctx *Context) (string, error) | Expr[string]](heading V) *Section {
	s.heading = setting[string](heading)

	return s
}

// Description sets the text shown under the heading, as Heading
// takes it. An empty description is left out.
func (s *Section) Description[V string | func(ctx *Context) (string, error) | Expr[string]](description V) *Section {
	s.description = setting[string](description)

	return s
}

// Node returns the section with its fixed heading and description, without
// the components inside it.
func (s *Section) Node() Node {
	return Node{Type: "section", Props: map[string]any{"heading": s.heading.value, "description": textOrNull(s.description.value)}}
}

// Render returns the section as the frontend receives it for the request and
// the form's state in ctx, without the components inside it.
func (s *Section) Render(*Context) (Node, error) {
	return Node{Type: "section", Props: map[string]any{
		"heading":     Prop[string]{s.heading},
		"description": MapProp(Prop[string]{s.description}, textOrNull),
	}}, nil
}

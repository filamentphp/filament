package filament

import "slices"

// Section groups components under a heading.
type Section struct {
	key          string
	schemaUsing  func(ctx *Context) ([]Component, error)
	afterUpdated func(ctx *Context) error
	statePath    string
	heading      prop[string]
	description  prop[string]
	schema       []Component
	hidden       prop[bool]
	disabled     prop[bool]
}

// NewSection returns a section with this heading.
func NewSection(heading string) *Section {
	return &Section{heading: fixed(heading)}
}

// WithHeadingUsing works out the heading from ctx each time the section
// renders, such as from another field's value.
func (s *Section) WithHeadingUsing(heading func(ctx *Context) (string, error)) *Section {
	s.heading = using(heading)

	return s
}

// WithDescription sets the text shown under the heading.
func (s *Section) WithDescription(description string) *Section {
	s.description = fixed(description)

	return s
}

// WithDescriptionUsing works out the text shown under the heading from ctx
// each time the section renders. An empty description is left out.
func (s *Section) WithDescriptionUsing(description func(ctx *Context) (string, error)) *Section {
	s.description = using(description)

	return s
}

// WithKey sets the key that addresses the section and nests the keys of the
// components inside it, as a [MethodComponent]'s Key does. A section only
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

// WithSchemaUsing works out the components inside the section from ctx each
// time the form renders, submits or runs a method, instead of
// [Section.WithSchema], such as different fields for each type of account.
// Make the fields it reads Live to show the change at once. A field that
// appears starts with its default, and one that disappears leaves the form's
// state, validation and submission. Its components' keys can't be checked
// when the app starts, so two with the same key fail the request instead. The
// values it reads come from the browser, so a user can make any of its
// branches appear, submit the values of its fields and call their methods.
// Decide what the user may change from the request, such as their
// permissions, never from the form's state alone.
func (s *Section) WithSchemaUsing(schema func(ctx *Context) ([]Component, error)) *Section {
	s.schemaUsing = schema

	return s
}

// WithAfterStateUpdated runs hook after a field inside the section changes,
// once that field's own hooks ran, as [AfterStateUpdatedComponent] describes.
func (s *Section) WithAfterStateUpdated(hook func(ctx *Context) error) *Section {
	s.afterUpdated = hook

	return s
}

// Hidden hides the section and everything inside it, as [Hideable]
// describes.
func (s *Section) Hidden() *Section {
	s.hidden = fixed(true)

	return s
}

// WithHiddenUsing hides the section and everything inside it when hidden
// returns true, as [Hideable] describes.
func (s *Section) WithHiddenUsing(hidden func(ctx *Context) (bool, error)) *Section {
	s.hidden = using(hidden)

	return s
}

// WithVisibleUsing shows the section only when visible returns true, the
// opposite of WithHiddenUsing.
func (s *Section) WithVisibleUsing(visible func(ctx *Context) (bool, error)) *Section {
	s.hidden = using(func(ctx *Context) (bool, error) {
		shown, err := visible(ctx)

		return !shown, err
	})

	return s
}

// Disabled disables every field inside the section, as [Disableable]
// describes.
func (s *Section) Disabled() *Section {
	s.disabled = fixed(true)

	return s
}

// WithDisabledUsing disables every field inside the section when disabled
// returns true, as [Disableable] describes.
func (s *Section) WithDisabledUsing(disabled func(ctx *Context) (bool, error)) *Section {
	s.disabled = using(disabled)

	return s
}

// IsHidden reports whether the section is hidden for ctx.
func (s *Section) IsHidden(ctx *Context) (bool, error) { return s.hidden.resolve(ctx, ctx.State) }

// IsDisabled reports whether the section is disabled for ctx.
func (s *Section) IsDisabled(ctx *Context) (bool, error) {
	return s.disabled.resolve(ctx, ctx.State)
}

// IsDynamic reports whether [Section.WithSchemaUsing] sets the components
// inside the section.
func (s *Section) IsDynamic() bool { return s.schemaUsing != nil }

// ResolveSchema returns the components that [Section.WithSchemaUsing]
// works out from ctx.
func (s *Section) ResolveSchema(ctx *Context) ([]Component, error) {
	return s.schemaUsing(ctx)
}

// AfterStateUpdated returns the hook that [Section.WithAfterStateUpdated]
// sets, or nil.
func (s *Section) AfterStateUpdated() func(ctx *Context) error { return s.afterUpdated }

// sectionProps are the props of a section.
type sectionProps struct {
	Heading     string `json:"heading"`
	Description string `json:"description,omitempty"`
}

// Node returns the section with its fixed heading and description, without
// the components inside it.
func (s *Section) Node() Node {
	return Node{Type: "section", Props: sectionProps{s.heading.value, s.description.value}}
}

// Render returns the section as the frontend receives it for the request and
// the form's state in ctx, without the components inside it.
func (s *Section) Render(ctx *Context) (Node, error) {
	heading, err := s.heading.resolve(ctx, ctx.State)
	if err != nil {
		return Node{}, err
	}

	description, err := s.description.resolve(ctx, ctx.State)
	if err != nil {
		return Node{}, err
	}

	return Node{Type: "section", Props: sectionProps{heading, description}}, nil
}

// Schema returns the components inside the section.
func (s *Section) Schema() []Component {
	return s.schema
}

// Key returns the key that [Section.WithKey] sets, or "" for none.
func (s *Section) Key() string { return s.key }

// Methods returns none: a section only has a key.
func (s *Section) Methods() map[string]Method { return nil }

// StatePath returns the path that [Section.WithStatePath] sets, or "" for
// none.
func (s *Section) StatePath() string { return s.statePath }

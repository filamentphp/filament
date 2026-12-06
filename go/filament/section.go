package filament

import "slices"

// Section groups components under a heading.
type Section struct {
	key          string
	schemaUsing  func(ctx *Context) ([]Component, error)
	afterUpdated func(ctx *Context) error
	statePath    string
	heading      string
	description  string
	schema       []Component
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

// WithSchemaUsing works out the components inside the section from ctx each
// time the form renders, submits or runs a method, instead of
// [Section.WithSchema], such as different fields for each type of account.
// Make the fields it reads Live to show the change at once. A field that
// appears starts with its default, and one that disappears leaves the form's
// values, validation and submission. Its components' keys can't be checked
// when the app starts, so two with the same key fail the request instead.
// The values it reads come from the browser, so a user can make any of its
// branches appear, submit the values of its fields and call their methods.
// Decide what the user may change from the request, such as their
// permissions, never from the form's values alone. Give each component with a
// hook that it returns a key of its own in each branch: a hook that an
// earlier hook's change replaces with another component in the same place
// only stops running when their keys, types or props differ.
func (s *Section) WithSchemaUsing(schema func(ctx *Context) ([]Component, error)) *Section {
	s.schemaUsing = schema

	return s
}

// WithAfterStateUpdated runs hook after a field inside the section changes,
// once that field's own hooks ran, as [AfterStateUpdater] describes.
func (s *Section) WithAfterStateUpdated(hook func(ctx *Context) error) *Section {
	s.afterUpdated = hook

	return s
}

// IsDynamic reports whether [Section.WithSchemaUsing] sets the components
// inside the section.
func (s *Section) IsDynamic() bool { return s.schemaUsing != nil }

// ResolveComponents returns the components that [Section.WithSchemaUsing]
// works out from ctx.
func (s *Section) ResolveComponents(ctx *Context) ([]Component, error) {
	return s.schemaUsing(ctx)
}

// AfterStateUpdatedHook returns the hook that [Section.WithAfterStateUpdated]
// sets, or nil.
func (s *Section) AfterStateUpdatedHook() func(ctx *Context) error { return s.afterUpdated }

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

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

// SchemaUsing works out the components inside the section from ctx each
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
func (s *Section) SchemaUsing(schema func(ctx *Context) ([]Component, error)) *Section {
	s.schemaUsing = schema

	return s
}

// WithAfterStateUpdated runs hook after a field inside the section changes,
// once that field's own hooks ran, as [AfterStateUpdatedComponent] describes.
func (s *Section) WithAfterStateUpdated(hook func(ctx *Context) error) *Section {
	s.afterUpdated = hook

	return s
}

// Hidden sets whether the section and everything inside it are hidden, as
// [Hideable] describes: a bool, a callback, or an [Expr] that the browser
// follows as the user changes the form, such as
// State("has_company").IsTrue().Not().
func (s *Section) Hidden[V bool | func(ctx *Context) (bool, error) | Expr[bool]](hidden V) *Section {
	s.hidden = setting[bool](hidden)

	return s
}

// Visible sets whether the section shows, the opposite of Hidden.
func (s *Section) Visible[V bool | func(ctx *Context) (bool, error) | Expr[bool]](visible V) *Section {
	s.hidden = not(setting[bool](visible))

	return s
}

// Disabled sets whether every field inside the section is disabled, as
// [Disableable] describes, and takes what Hidden takes.
func (s *Section) Disabled[V bool | func(ctx *Context) (bool, error) | Expr[bool]](disabled V) *Section {
	s.disabled = setting[bool](disabled)

	return s
}

// HiddenSetting returns what Hidden sets.
func (s *Section) HiddenSetting() Prop[bool] { return Prop[bool]{s.hidden} }

// DisabledSetting returns what Disabled sets.
func (s *Section) DisabledSetting() Prop[bool] { return Prop[bool]{s.disabled} }

// IsDynamic reports whether [Section.SchemaUsing] sets the components
// inside the section.
func (s *Section) IsDynamic() bool { return s.schemaUsing != nil }

// ResolveSchema returns the components that [Section.SchemaUsing]
// works out from ctx.
func (s *Section) ResolveSchema(ctx *Context) ([]Component, error) {
	return s.schemaUsing(ctx)
}

// AfterStateUpdated returns the hook that [Section.WithAfterStateUpdated]
// sets, or nil.
func (s *Section) AfterStateUpdated() func(ctx *Context) error { return s.afterUpdated }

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

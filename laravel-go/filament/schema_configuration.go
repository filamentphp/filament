package filament

import "slices"

// Schema configures a fixed component list and its presentation columns.
// It adds no key, state path, binding or persistence boundary. Assigning it
// snapshots its configuration, but does not clone the components themselves.
// The zero Schema is an empty, one-column schema.
type Schema struct {
	components []Component
	columns    int
}

// NewSchema returns a one-column schema containing components.
func NewSchema(components []Component) *Schema {
	return (&Schema{}).Components(components)
}

// Components replaces the fixed component list.
func (s *Schema) Components(components []Component) *Schema {
	s.components = slices.Clone(components)

	return s
}

// Columns sets a positive column count, panicking for zero or negative counts.
// Columns apply on screens at least 64rem wide; smaller screens use one.
func (s *Schema) Columns(count int) *Schema {
	if count < 1 {
		panic("filament: schema columns must be a positive integer")
	}
	s.columns = count

	return s
}

func (s *Schema) snapshot() *Schema {
	if s == nil {
		return NewSchema(nil)
	}

	return &Schema{components: slices.Clone(s.components), columns: s.columns}
}

func (s *Schema) children() []Component {
	if s == nil {
		return nil
	}

	return s.components
}

func (s *Schema) wireColumns() int {
	if s == nil || s.columns <= 1 {
		return 0
	}

	return s.columns
}

func fixedSchema[V []Component | *Schema](value V) *Schema {
	switch value := any(value).(type) {
	case []Component:
		return NewSchema(value)
	case *Schema:
		return value.snapshot()
	}

	panic("filament: invalid schema configuration")
}

func schemaSetting[V []Component | *Schema | func(*Context) ([]Component, error) | func(*Context) (*Schema, error)](value V) Prop[*Schema] {
	switch value := any(value).(type) {
	case []Component:
		return fixed(NewSchema(value))
	case *Schema:
		return fixed(value.snapshot())
	case func(*Context) ([]Component, error):
		return Prop[*Schema]{using: func(ctx *Context) (*Schema, error) {
			components, err := value(ctx)
			return NewSchema(components), err
		}}
	case func(*Context) (*Schema, error):
		return Prop[*Schema]{using: func(ctx *Context) (*Schema, error) {
			schema, err := value(ctx)
			return schema.snapshot(), err
		}}
	}

	panic("filament: invalid schema configuration")
}

package filament

// SchemaGroup wraps a schema without adding a heading, border or form.
type SchemaGroup struct {
	ComponentBase[*SchemaGroup]
}

// NewSchemaGroup takes the same content as [ComponentBase.Schema].
func NewSchemaGroup[V SchemaContent](schema V) *SchemaGroup {
	group := &SchemaGroup{}
	group.ComponentBase = NewComponentBase(group)

	return group.Schema(schema)
}

// Node returns the group's type.
func (g *SchemaGroup) Node() Node { return Node{Type: "group"} }

// LocalItemSupport allows groups in local repeater items.
func (g *SchemaGroup) LocalItemSupport() LocalItemSupport {
	return LocalItemSupport{Component: g}
}

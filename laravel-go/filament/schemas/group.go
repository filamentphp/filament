package schemas

import "github.com/filamentphp/filament-laravel-go"

// Group wraps a schema without adding a heading, border or form.
type Group = filament.SchemaGroup

// NewGroup takes the same content as [filament.ComponentBase.Schema].
func NewGroup[V filament.SchemaContent](schema V) *Group {
	return filament.NewSchemaGroup(schema)
}

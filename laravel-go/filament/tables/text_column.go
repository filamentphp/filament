package tables

import "github.com/filamentphp/filament-laravel-go"

// TextColumn displays an attribute or computed value as plain text.
type TextColumn struct {
	filament.ColumnBase[*TextColumn]
}

var _ filament.Column = (*TextColumn)(nil)

// NewTextColumn binds the cell to the attribute with this name.
func NewTextColumn(name string) *TextColumn {
	column := &TextColumn{}
	column.ColumnBase = filament.NewColumnBase(column, "text-column", name)

	return column
}

// NewTextColumnFromAttribute binds the cell to the case's attribute, with the
// attribute's label and sortability.
func NewTextColumnFromAttribute(attributeCase filament.HasAttribute) *TextColumn {
	return filament.FromAttribute(attributeCase, NewTextColumn)
}

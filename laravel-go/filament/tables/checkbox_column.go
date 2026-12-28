package tables

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

// CheckboxColumn edits a boolean value in a table row.
type CheckboxColumn struct {
	filament.EditableColumnBase[*CheckboxColumn, bool]
}

var _ filament.Column = (*CheckboxColumn)(nil)

// NewCheckboxColumn binds a checkbox to a named attribute.
func NewCheckboxColumn(name string) *CheckboxColumn {
	column := &CheckboxColumn{}
	column.EditableColumnBase = filament.NewEditableColumnBase[bool](column, "checkbox-column", name, forms.NewCheckbox)

	return column
}

// NewCheckboxColumnFromAttribute keeps the case's access checks, label, sorting and rules.
func NewCheckboxColumnFromAttribute(attributeCase filament.HasAttribute) *CheckboxColumn {
	return filament.FromAttribute(attributeCase, NewCheckboxColumn)
}

package forms

import "github.com/filamentphp/filament-laravel-go"

// Checkbox holds a boolean value.
type Checkbox = filament.Checkbox

// NewCheckbox returns an unchecked field for the form value name.
func NewCheckbox(name string) *Checkbox { return filament.NewCheckbox(name) }

// NewCheckboxFromAttribute returns a checkbox named after the case, with its
// attribute's label and rules.
func NewCheckboxFromAttribute(attributeCase filament.HasAttribute) *Checkbox {
	return filament.FromAttribute(attributeCase, NewCheckbox)
}

// NewCheckboxFromPivotAttribute returns a checkbox for a value on the link
// to the parent record, named pivot.{name}, with its attribute's label and
// rules, as [filament.FromPivotAttribute] describes.
func NewCheckboxFromPivotAttribute(attributeCase filament.HasAttribute) *Checkbox {
	return filament.FromPivotAttribute(attributeCase, NewCheckbox)
}

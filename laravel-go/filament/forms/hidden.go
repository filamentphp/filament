package forms

import "github.com/filamentphp/filament-laravel-go"

// Hidden holds a browser-editable value without a visible control.
type Hidden = filament.Hidden

// NewHidden returns a hidden field for the form value name.
func NewHidden(name string) *Hidden { return filament.NewHidden(name) }

// NewHiddenFromAttribute returns a hidden field named after the case, with its
// attribute's label and rules.
func NewHiddenFromAttribute(attributeCase filament.HasAttribute) *Hidden {
	return filament.FromAttribute(attributeCase, NewHidden)
}

// NewHiddenFromPivotAttribute returns a hidden field for a value on the link
// to the parent record, named pivot.{name}, with its attribute's label and
// rules, as [filament.FromPivotAttribute] describes.
func NewHiddenFromPivotAttribute(attributeCase filament.HasAttribute) *Hidden {
	return filament.FromPivotAttribute(attributeCase, NewHidden)
}

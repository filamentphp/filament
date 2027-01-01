package forms

import "github.com/filamentphp/filament-laravel-go"

// Toggle is an on/off switch for a boolean value.
type Toggle = filament.Toggle

// NewToggle returns a toggle that's off for the form value name.
func NewToggle(name string) *Toggle { return filament.NewToggle(name) }

// NewToggleFromAttribute returns a toggle named after the case, with its
// attribute's label and rules.
func NewToggleFromAttribute(attributeCase filament.HasAttribute) *Toggle {
	return filament.FromAttribute(attributeCase, NewToggle)
}

// NewToggleFromPivotAttribute returns a toggle for a value on the link
// to the parent record, named pivot.{name}, with its attribute's label and
// rules, as [filament.FromPivotAttribute] describes.
func NewToggleFromPivotAttribute(attributeCase filament.HasAttribute) *Toggle {
	return filament.FromPivotAttribute(attributeCase, NewToggle)
}

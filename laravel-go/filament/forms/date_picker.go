package forms

import "github.com/filamentphp/filament-laravel-go"

// DatePicker edits a calendar date without converting its time zone.
type DatePicker struct{ picker[*DatePicker] }

var _ filament.Field = (*DatePicker)(nil)

// NewDatePicker returns a native date input.
func NewDatePicker(name string) *DatePicker {
	field := &DatePicker{}
	field.init(field, name, "date-time-picker")
	field.hasTime = filament.NewProp[bool](false)
	field.dateOnly = true

	return field
}

// NewDatePickerFromAttribute uses the attribute's name, label, rules and access.
func NewDatePickerFromAttribute(attributeCase filament.HasAttribute) *DatePicker {
	return filament.FromAttribute(attributeCase, NewDatePicker)
}

// NewDatePickerFromPivotAttribute returns a date picker for a value on the link
// to the parent record, named pivot.{name}, with its attribute's label and
// rules, as [filament.FromPivotAttribute] describes.
func NewDatePickerFromPivotAttribute(attributeCase filament.HasAttribute) *DatePicker {
	return filament.FromPivotAttribute(attributeCase, NewDatePicker)
}

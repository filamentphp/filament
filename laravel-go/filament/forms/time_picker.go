package forms

import "github.com/filamentphp/filament-laravel-go"

// TimePicker edits a time without a date.
type TimePicker struct{ picker[*TimePicker] }

var _ filament.Field = (*TimePicker)(nil)

// NewTimePicker returns a native clock input with seconds.
func NewTimePicker(name string) *TimePicker {
	field := &TimePicker{}
	field.init(field, name, "date-time-picker")
	field.hasDate = filament.NewProp[bool](false)
	field.timeOnly = true

	return field
}

// NewTimePickerFromAttribute uses the attribute's name, label, rules and access.
func NewTimePickerFromAttribute(attributeCase filament.HasAttribute) *TimePicker {
	return filament.FromAttribute(attributeCase, NewTimePicker)
}

// NewTimePickerFromPivotAttribute returns a time picker for a value on the link
// to the parent record, named pivot.{name}, with its attribute's label and
// rules, as [filament.FromPivotAttribute] describes.
func NewTimePickerFromPivotAttribute(attributeCase filament.HasAttribute) *TimePicker {
	return filament.FromPivotAttribute(attributeCase, NewTimePicker)
}

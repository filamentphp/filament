package forms

import "github.com/filamentphp/filament-laravel-go"

// Checkbox holds a boolean value.
type Checkbox = filament.Checkbox

// NewCheckbox returns an unchecked field for the form value name.
func NewCheckbox(name string) *Checkbox { return filament.NewCheckbox(name) }

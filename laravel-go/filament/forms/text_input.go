package forms

import "github.com/filamentphp/filament-laravel-go"

// InputType sets the HTML input type and how a text input validates.
type InputType = filament.InputType

// Supported input types.
const (
	InputTypeText     = filament.InputTypeText
	InputTypeEmail    = filament.InputTypeEmail
	InputTypePassword = filament.InputTypePassword
	InputTypeTel      = filament.InputTypeTel
	InputTypeURL      = filament.InputTypeURL
	InputTypeNumeric  = filament.InputTypeNumeric
	InputTypeInteger  = filament.InputTypeInteger
)

// Text input defaults.
const (
	DefaultCopyMessage = filament.DefaultCopyMessage
	DefaultTelRegex    = filament.DefaultTelRegex
)

// TextInput is a single-line text field.
type TextInput = filament.TextInput

// NewTextInput returns a text input for the form value name.
func NewTextInput(name string) *TextInput { return filament.NewTextInput(name) }

// NewTextInputFromAttribute returns a text input named after the case, with its
// attribute's label and rules.
func NewTextInputFromAttribute(attributeCase filament.HasAttribute) *TextInput {
	return filament.FromAttribute(attributeCase, NewTextInput)
}

// NewTextInputFromPivotAttribute returns a text input for a value on the link
// to the parent record, named pivot.{name}, with its attribute's label and
// rules, as [filament.FromPivotAttribute] describes.
func NewTextInputFromPivotAttribute(attributeCase filament.HasAttribute) *TextInput {
	return filament.FromPivotAttribute(attributeCase, NewTextInput)
}

// Mask is a dynamic mask the frontend registers by name.
type Mask = filament.Mask

// NewMask returns the dynamic mask the frontend registers as name.
func NewMask(name string) *Mask { return filament.NewMask(name) }

// NewMoneyMask returns the built-in money mask.
func NewMoneyMask() *Mask { return filament.NewMoneyMask() }

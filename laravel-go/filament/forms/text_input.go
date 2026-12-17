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

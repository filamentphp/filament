package filament

import (
	"context"
	"fmt"
	"strings"

	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

// TextInput is a single-line text field.
type TextInput struct {
	fieldBase[*TextInput]

	kind        string
	value       string
	placeholder string
	prefix      string
	suffix      string
	maxLength   int
}

// NewTextInput returns a text input for the form value name. Until
// [TextInput.WithLabel] sets one, its label comes from the name, as in
// Filament PHP: `site_name` is labelled "Site name".
func NewTextInput(name string) *TextInput {
	input := &TextInput{kind: "text"}
	input.fieldBase = newFieldBase(input, name)

	return input
}

// Email accepts only email addresses, and shows the email keyboard on phones.
func (t *TextInput) Email() *TextInput {
	t.kind = "email"

	return t
}

// WithDefault sets the value the input starts with when the form has none.
func (t *TextInput) WithDefault(value string) *TextInput {
	t.value = value

	return t
}

// WithPlaceholder sets the text shown in the empty input.
func (t *TextInput) WithPlaceholder(placeholder string) *TextInput {
	t.placeholder = placeholder

	return t
}

// WithPrefix shows text before the input, such as https://.
func (t *TextInput) WithPrefix(prefix string) *TextInput {
	t.prefix = prefix

	return t
}

// WithSuffix shows text after the input, such as a unit.
func (t *TextInput) WithSuffix(suffix string) *TextInput {
	t.suffix = suffix

	return t
}

// WithMaxLength limits the value to this many characters. 0 means no limit.
func (t *TextInput) WithMaxLength(length int) *TextInput {
	t.maxLength = length

	return t
}

func (t *TextInput) defaultValue() any { return t.value }

// hydrate converts filled numbers to text.
func (t *TextInput) hydrate(value any) any { return textOf(value, false) }

// dehydrate submits an empty value as nil, as Filament PHP does, whether or
// not the app converts empty strings itself.
func (t *TextInput) dehydrate(value any) any {
	if value == "" {
		return nil
	}

	return value
}

func (t *TextInput) validate(ctx context.Context, value any, _ FormState) (string, error) {
	label := attribute(t.label)

	text, ok := value.(string)
	if !ok && value != nil {
		return fmt.Sprintf("The %s field must be a string.", label), nil
	}

	switch {
	case strings.TrimSpace(text) == "":
		if t.required {
			return fmt.Sprintf("The %s field is required.", label), nil
		}
	case t.maxLength > 0 && len([]rune(text)) > t.maxLength:
		return fmt.Sprintf("The %s field must not be greater than %d characters.", label, t.maxLength), nil
	case t.kind == "email" && rule.Email.Validate(ctx, validation.Field{Value: text}) != nil:
		return fmt.Sprintf("The %s field must be a valid email address.", label), nil
	}

	return "", nil
}

// Node returns the text input as the frontend receives it.
func (t *TextInput) Node() Node {
	props := textInputProps{
		AfterStateUpdated: t.afterUpdated != nil && !t.disabled,
		Disabled:          t.disabled,
		HelperText:        optionalText(t.helperText),
		Label:             t.label,
		Name:              t.name,
		Placeholder:       optionalText(t.placeholder),
		Prefix:            optionalText(t.prefix),
		Required:          t.required,
		Suffix:            optionalText(t.suffix),
		Type:              t.kind,
	}
	if maxLength := t.maxLength; maxLength > 0 {
		props.MaxLength = &maxLength
	}

	return Node{Type: "text-input", Props: props}
}

// textInputProps are the props of a text input, as `TextInputFieldProps` in
// `ui/core/contract.ts` types them. Their fields are in the order of their
// keys, as a map's would be.
type textInputProps struct {
	AfterStateUpdated bool    `json:"afterStateUpdated"`
	Disabled          bool    `json:"disabled"`
	HelperText        *string `json:"helperText"`
	Label             string  `json:"label"`
	MaxLength         *int    `json:"maxLength"`
	Name              string  `json:"name"`
	Placeholder       *string `json:"placeholder"`
	Prefix            *string `json:"prefix"`
	Required          bool    `json:"required"`
	Suffix            *string `json:"suffix"`
	Type              string  `json:"type"`
}

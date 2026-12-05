package filament

import (
	"context"
	"fmt"
	"strings"
	"unicode"
)

// TextInput is a single-line text field.
type TextInput struct {
	name        string
	label       string
	kind        string
	value       string
	placeholder string
	helperText  string
	prefix      string
	suffix      string
	required    bool
	disabled    bool
	maxLength   int
}

// NewTextInput returns a text input for the form value name, labelled with
// the name until [TextInput.WithLabel] sets one.
func NewTextInput(name string) *TextInput {
	return &TextInput{name: name, label: name, kind: "text"}
}

// WithLabel sets the label shown above the input.
func (t *TextInput) WithLabel(label string) *TextInput {
	t.label = label

	return t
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

// WithHelperText sets the text shown under the input.
func (t *TextInput) WithHelperText(text string) *TextInput {
	t.helperText = text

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

// Required requires a value.
func (t *TextInput) Required() *TextInput {
	t.required = true

	return t
}

// Disabled stops the user changing the value. The form doesn't submit it.
func (t *TextInput) Disabled() *TextInput {
	t.disabled = true

	return t
}

// WithMaxLength limits the value to this many characters.
func (t *TextInput) WithMaxLength(length int) *TextInput {
	t.maxLength = length

	return t
}

func (t *TextInput) fieldName() string { return t.name }

func (t *TextInput) isDisabled() bool { return t.disabled }

func (t *TextInput) defaultValue() any { return t.value }

// dehydrate submits an empty value as nil, as Filament PHP does, whether or
// not the app converts empty strings itself.
func (t *TextInput) dehydrate(value any) any {
	if value == "" {
		return nil
	}

	return value
}

func (t *TextInput) validate(_ context.Context, value any, _ FormState) (string, error) {
	label := strings.ToLower(t.label)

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
	case t.kind == "email" && !isEmail(text):
		return fmt.Sprintf("The %s field must be a valid email address.", label), nil
	}

	return "", nil
}

func isEmail(text string) bool {
	local, domain, found := strings.Cut(text, "@")

	return found && local != "" && strings.Contains(domain, ".") && !strings.Contains(domain, "@") &&
		!strings.ContainsFunc(text, unicode.IsSpace)
}

// Node returns the text input as the frontend receives it.
func (t *TextInput) Node() Node {
	props := map[string]any{
		"name":        t.name,
		"label":       t.label,
		"type":        t.kind,
		"placeholder": nullable(t.placeholder),
		"helperText":  nullable(t.helperText),
		"prefix":      nullable(t.prefix),
		"suffix":      nullable(t.suffix),
		"required":    t.required,
		"disabled":    t.disabled,
		"maxLength":   nil,
	}
	if t.maxLength > 0 {
		props["maxLength"] = t.maxLength
	}

	return Node{Type: "text-input", Props: props}
}

func (t *TextInput) render(scope) (Node, error) {
	return t.Node(), nil
}

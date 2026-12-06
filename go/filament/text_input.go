package filament

import (
	"fmt"
	"strings"

	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

// TextInput is a single-line text field.
type TextInput struct {
	FieldBase[*TextInput]

	email       prop[bool]
	password    bool
	value       string
	placeholder prop[string]
	prefix      prop[string]
	suffix      prop[string]
	maxLength   prop[int]
}

// NewTextInput returns a text input for the form value name. Until
// [TextInput.WithLabel] sets one, its label comes from the name, as in
// Filament PHP: `site_name` is labelled "Site name".
func NewTextInput(name string) *TextInput {
	input := &TextInput{}
	input.FieldBase = NewFieldBase(input, "text-input", name)

	return input
}

// Password hides what the user types, for a password. Its value still
// reaches the browser when the form fills or a hook sets it, so leave
// passwords out of [Form.WithFill], and hash them with
// WithDehydrateStateUsing or in the submit handler.
func (t *TextInput) Password() *TextInput {
	t.password = true

	return t
}

// Email accepts only email addresses, and shows the email keyboard on phones.
func (t *TextInput) Email() *TextInput {
	t.email = fixed(true)

	return t
}

// WithEmailUsing accepts only email addresses when email returns true, from
// ctx each time the form renders and validates, such as when another field
// chooses how to contact someone.
func (t *TextInput) WithEmailUsing(email func(ctx *Context) (bool, error)) *TextInput {
	t.email = using(email)

	return t
}

// WithDefault sets the value the input starts with when the form has none.
func (t *TextInput) WithDefault(value string) *TextInput {
	t.value = value

	return t
}

// WithPlaceholder sets the text shown in the empty input.
func (t *TextInput) WithPlaceholder(placeholder string) *TextInput {
	t.placeholder = fixed(placeholder)

	return t
}

// WithPlaceholderUsing works out the text shown in the empty input from ctx
// each time the form renders. An empty text shows none.
func (t *TextInput) WithPlaceholderUsing(placeholder func(ctx *Context) (string, error)) *TextInput {
	t.placeholder = using(placeholder)

	return t
}

// WithPrefix shows text before the input, such as https://.
func (t *TextInput) WithPrefix(prefix string) *TextInput {
	t.prefix = fixed(prefix)

	return t
}

// WithPrefixUsing works out the text shown before the input from ctx each
// time the form renders. An empty text shows none.
func (t *TextInput) WithPrefixUsing(prefix func(ctx *Context) (string, error)) *TextInput {
	t.prefix = using(prefix)

	return t
}

// WithSuffix shows text after the input, such as a unit.
func (t *TextInput) WithSuffix(suffix string) *TextInput {
	t.suffix = fixed(suffix)

	return t
}

// WithSuffixUsing works out the text shown after the input from ctx each time
// the form renders, such as a unit that another field chooses. An empty text
// shows none.
func (t *TextInput) WithSuffixUsing(suffix func(ctx *Context) (string, error)) *TextInput {
	t.suffix = using(suffix)

	return t
}

// WithMaxLength limits the value to this many characters. 0 means no limit.
func (t *TextInput) WithMaxLength(length int) *TextInput {
	t.maxLength = fixed(length)

	return t
}

// WithMaxLengthUsing works out the limit on the value's characters from ctx
// each time the form renders and validates. 0 means no limit.
func (t *TextInput) WithMaxLengthUsing(length func(ctx *Context) (int, error)) *TextInput {
	t.maxLength = using(length)

	return t
}

// DefaultState returns WithDefault's value.
func (t *TextInput) DefaultState() any { return t.value }

// HydrateState converts filled numbers to text.
func (t *TextInput) HydrateState(value any) any { return textOf(value, false) }

// DehydrateState submits an empty value as nil, as Filament PHP does, whether or
// not the app converts empty strings itself.
func (t *TextInput) DehydrateState(value any) any {
	if value == "" {
		return nil
	}

	return value
}

// ValidateState checks the value is text within WithMaxLength, and an email
// address for an Email input.
func (t *TextInput) ValidateState(ctx *Context, value any, field ResolvedField) (string, error) {
	label := field.Attribute()

	text, ok := value.(string)
	if !ok && value != nil {
		return fmt.Sprintf("The %s field must be a string.", label), nil
	}

	if strings.TrimSpace(text) == "" {
		return field.RequiredError(nil), nil
	}

	maxLength, err := t.maxLength.resolve(ctx, ctx.State)
	if err != nil {
		return "", err
	}

	if maxLength > 0 && len([]rune(text)) > maxLength {
		return fmt.Sprintf("The %s field must not be greater than %d characters.", label, maxLength), nil
	}

	email, err := t.email.resolve(ctx, ctx.State)
	if err != nil {
		return "", err
	}

	if email && rule.Email.Validate(ctx, validation.Field{Value: text}) != nil {
		return fmt.Sprintf("The %s field must be a valid email address.", label), nil
	}

	return "", nil
}

// FieldProps returns the input's type, placeholder, prefix, suffix and
// maximum length for the form's values in ctx.
func (t *TextInput) FieldProps(ctx *Context, _ ResolvedField) (any, error) {
	email, err := t.email.resolve(ctx, ctx.State)
	if err != nil {
		return nil, err
	}

	texts := make([]*string, 3)
	for index, text := range []prop[string]{t.placeholder, t.prefix, t.suffix} {
		resolved, err := text.resolve(ctx, ctx.State)
		if err != nil {
			return nil, err
		}

		texts[index] = optionalText(resolved)
	}

	maxLength, err := t.maxLength.resolve(ctx, ctx.State)
	if err != nil {
		return nil, err
	}

	kind := "text"

	switch {
	case t.password:
		kind = "password"
	case email:
		kind = "email"
	}

	var limit *int
	if maxLength > 0 {
		limit = &maxLength
	}

	return map[string]any{
		"type":        kind,
		"placeholder": texts[0],
		"prefix":      texts[1],
		"suffix":      texts[2],
		"maxLength":   limit,
	}, nil
}

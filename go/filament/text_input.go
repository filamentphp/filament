package filament

import (
	"fmt"
	"strings"

	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

// InputType is what a [TextInput] holds, which sets its HTML input type and
// how it validates. Any other value is text.
type InputType string

const (
	// InputTypeText is any text.
	InputTypeText InputType = "text"
	// InputTypeEmail is an email address, which validates as one, with the
	// email keyboard on phones.
	InputTypeEmail InputType = "email"
	// InputTypePassword is a password, which hides what the user types.
	InputTypePassword InputType = "password"
	// InputTypeTel is a phone number, which validates as one, with the phone
	// keyboard on phones.
	InputTypeTel InputType = "tel"
	// InputTypeURL is an http or https URL, which validates as one, with the
	// URL keyboard on phones.
	InputTypeURL InputType = "url"
)

// telCheck accepts a phone number: an optional `+`, an optional bracketed
// area code, then digits, spaces, `-`, `.` and `/`.
var telCheck = rule.Regex(`^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r ./0-9]*$`)

// TextInput is a single-line text field.
type TextInput struct {
	FieldBase[*TextInput]

	inputType   prop[InputType]
	value       prop[string]
	placeholder prop[string]
	prefix      prop[string]
	suffix      prop[string]
	maxLength   prop[int]
}

// NewTextInput returns a text input for the form value name. Until
// [TextInput.WithLabel] sets one, its label comes from the name: `site_name`
// is labelled "Site name".
func NewTextInput(name string) *TextInput {
	input := &TextInput{inputType: fixed(InputTypeText)}
	input.FieldBase = NewFieldBase(input, "text-input", name)

	return input
}

// known returns the input type, or [InputTypeText] for one that isn't a
// constant here, which the browser can't show.
func (t InputType) known() InputType {
	switch t {
	case InputTypeEmail, InputTypePassword, InputTypeTel, InputTypeURL:
		return t
	default:
		return InputTypeText
	}
}

// WithInputType sets what the input holds, as [InputType] describes.
func (t *TextInput) WithInputType(inputType InputType) *TextInput {
	t.inputType = fixed(inputType)

	return t
}

// WithInputTypeUsing works out what the input holds from ctx each time the
// form renders and validates, such as an email address or a phone number
// that another field chooses.
func (t *TextInput) WithInputTypeUsing(inputType func(ctx *Context) (InputType, error)) *TextInput {
	t.inputType = using(inputType)

	return t
}

// Email accepts only email addresses, as [InputTypeEmail] does.
func (t *TextInput) Email() *TextInput { return t.WithInputType(InputTypeEmail) }

// Password hides what the user types, as [InputTypePassword] does. Its value
// still reaches the browser when the form fills or a hook sets it, so leave
// passwords out of [Form.WithFillUsing], and hash them with
// WithSubmittedStateUsing or in the submit handler.
func (t *TextInput) Password() *TextInput { return t.WithInputType(InputTypePassword) }

// Tel accepts only phone numbers, as [InputTypeTel] does.
func (t *TextInput) Tel() *TextInput { return t.WithInputType(InputTypeTel) }

// URL accepts only http and https URLs, as [InputTypeURL] does.
func (t *TextInput) URL() *TextInput { return t.WithInputType(InputTypeURL) }

// WithDefault sets the value the input starts with when the form has none.
func (t *TextInput) WithDefault(value string) *TextInput {
	t.value = fixed(value)

	return t
}

// WithDefaultUsing works out the value the input starts with when the form
// has none from ctx, such as from the user's settings.
func (t *TextInput) WithDefaultUsing(value func(ctx *Context) (string, error)) *TextInput {
	t.value = using(value)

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

// DefaultState returns the value WithDefault or WithDefaultUsing sets.
func (t *TextInput) DefaultState(ctx *Context) (any, error) {
	return t.value.resolve(ctx, ctx.State)
}

// BrowserState converts filled numbers to text.
func (t *TextInput) BrowserState(_ *Context, value any) (any, error) {
	return textOf(value, false), nil
}

// SubmittedState submits an empty value as nil, whether or not the app
// converts empty strings itself.
func (t *TextInput) SubmittedState(_ *Context, value any) (any, error) {
	if value == "" {
		return nil, nil
	}

	return value, nil
}

// ValidateState checks the value is text within WithMaxLength, and an email
// address, phone number or URL for those input types.
func (t *TextInput) ValidateState(ctx *Context, value any, field ResolvedField) (string, error) {
	label := field.ValidationLabel()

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

	inputType, err := t.inputType.resolve(ctx, ctx.State)
	if err != nil {
		return "", err
	}

	// Laravel's own rules, so Filament accepts the values an app's rules do.
	var (
		check   rule.Check
		message string
	)

	switch inputType {
	case InputTypeEmail:
		check, message = rule.Email, "must be a valid email address"
	case InputTypeURL:
		check, message = rule.URLSchemes("http", "https"), "must be a valid URL"
	case InputTypeTel:
		check, message = telCheck, "must be a valid phone number"
	default:
		return "", nil
	}

	if check.Validate(ctx, validation.Field{Value: text}) != nil {
		return fmt.Sprintf("The %s field %s.", label, message), nil
	}

	return "", nil
}

// Props returns the input's type, placeholder, prefix, suffix and
// maximum length for the form's state in ctx.
func (t *TextInput) Props(ctx *Context, _ ResolvedField) (any, error) {
	inputType, err := t.inputType.resolve(ctx, ctx.State)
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

	var limit *int
	if maxLength > 0 {
		limit = &maxLength
	}

	return map[string]any{
		"type":        inputType.known(),
		"placeholder": texts[0],
		"prefix":      texts[1],
		"suffix":      texts[2],
		"maxLength":   limit,
	}, nil
}

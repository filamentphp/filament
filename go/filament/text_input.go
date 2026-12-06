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
	input.fieldBase = newFieldBase(input, name)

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

func (t *TextInput) validate(ctx context.Context, value any, state FormState, resolved resolvedField) (string, error) {
	label := attribute(resolved.label)

	text, ok := value.(string)
	if !ok && value != nil {
		return fmt.Sprintf("The %s field must be a string.", label), nil
	}

	if strings.TrimSpace(text) == "" {
		if resolved.required {
			return fmt.Sprintf("The %s field is required.", label), nil
		}

		return "", nil
	}

	maxLength, err := t.maxLength.resolve(ctx, state)
	if err != nil {
		return "", err
	}

	if maxLength > 0 && len([]rune(text)) > maxLength {
		return fmt.Sprintf("The %s field must not be greater than %d characters.", label, maxLength), nil
	}

	email, err := t.email.resolve(ctx, state)
	if err != nil {
		return "", err
	}

	if email && rule.Email.Validate(ctx, validation.Field{Value: text}) != nil {
		return fmt.Sprintf("The %s field must be a valid email address.", label), nil
	}

	return "", nil
}

// Node returns the text input with its fixed settings, as the frontend
// receives it, without those that callbacks work out.
func (t *TextInput) Node() Node {
	return Node{Type: "text-input", Props: t.props(
		resolvedField{path: t.name, hooks: t.afterUpdated != nil, label: t.label.value, helperText: t.helperText.value, required: t.required.value, disabled: t.disabled.value},
		t.email.value, t.placeholder.value, t.prefix.value, t.suffix.value, t.maxLength.value,
	)}
}

// Render returns the text input with its settings for the form's values
// ctx.State.
func (t *TextInput) Render(ctx *Context) (Node, error) {
	resolved, err := t.resolve(ctx, ctx.State)
	if err != nil || resolved.hidden {
		return hiddenNode("text-input"), err
	}

	email, err := t.email.resolve(ctx, ctx.State)
	if err != nil {
		return Node{}, err
	}

	texts := make([]string, 3)
	for index, text := range []prop[string]{t.placeholder, t.prefix, t.suffix} {
		if texts[index], err = text.resolve(ctx, ctx.State); err != nil {
			return Node{}, err
		}
	}

	maxLength, err := t.maxLength.resolve(ctx, ctx.State)
	if err != nil {
		return Node{}, err
	}

	return Node{Type: "text-input", Props: t.props(resolved, email, texts[0], texts[1], texts[2], maxLength)}, nil
}

func (t *TextInput) props(resolved resolvedField, email bool, placeholder, prefix, suffix string, maxLength int) textInputProps {
	kind := "text"

	switch {
	case t.password:
		kind = "password"
	case email:
		kind = "email"
	}

	props := textInputProps{
		AfterStateUpdated: t.hasHook(resolved),
		Live:              t.liveProp(resolved),
		Disabled:          resolved.disabled,
		HelperText:        optionalText(resolved.helperText),
		Label:             resolved.label,
		Name:              resolved.path,
		Placeholder:       optionalText(placeholder),
		Prefix:            optionalText(prefix),
		Required:          resolved.required,
		Suffix:            optionalText(suffix),
		Type:              kind,
	}
	if maxLength > 0 {
		props.MaxLength = &maxLength
	}

	return props
}

// textInputProps are the props of a text input, as `TextInputFieldProps` in
// `ui/core/contract.ts` types them. Their fields are in the order of their
// keys, as a map's would be.
type textInputProps struct {
	AfterStateUpdated bool        `json:"afterStateUpdated"`
	Disabled          bool        `json:"disabled"`
	HelperText        *string     `json:"helperText"`
	Label             string      `json:"label"`
	Live              *liveConfig `json:"live"`
	MaxLength         *int        `json:"maxLength"`
	Name              string      `json:"name"`
	Placeholder       *string     `json:"placeholder"`
	Prefix            *string     `json:"prefix"`
	Required          bool        `json:"required"`
	Suffix            *string     `json:"suffix"`
	Type              string      `json:"type"`
}

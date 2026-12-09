package filamentlaravel

import (
	"slices"
	"strconv"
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

// telCheck accepts a phone number: an optional `+`, an optional bracketed
// area code, then digits, spaces, `-`, `.` and `/`.
var telCheck = rule.Regex(`^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r ./0-9]*$`)

// TextInput is a single-line text field.
type TextInput struct {
	FieldBase[*TextInput]

	inputType   Prop[InputType]
	value       Prop[string]
	placeholder Prop[string]
	prefix      Prop[string]
	suffix      Prop[string]
	maxLength   Prop[int]
	datalist    Prop[[]string]
	revealable  Prop[bool]
}

// NewTextInput returns a text input for the form value name. Until
// [TextInput.Label] sets one, its label comes from the name: `site_name`
// is labelled "Site name".
func NewTextInput(name string) *TextInput {
	input := &TextInput{inputType: fixed(InputTypeText)}
	input.FieldBase = NewFieldBase(input, "text-input", name)

	return input
}

// InputType sets what the input holds, as [InputType] describes: an
// InputType, a callback that works it out from ctx each time the form renders
// and validates, or an [Expression] the browser follows as the user changes the
// form, such as an email address or a phone number that another field
// chooses:
//
//	InputType(filamentlaravel.Switch(filamentlaravel.State("contact_by"), filamentlaravel.InputTypeEmail,
//		filamentlaravel.Case("phone", filamentlaravel.InputTypeTel)))
func (t *TextInput) InputType[V InputType | func(ctx *Context) (InputType, error) | Expression[InputType]](inputType V) *TextInput {
	t.inputType = NewProp[InputType](inputType)

	return t
}

// Email accepts only email addresses, as [InputTypeEmail] does.
func (t *TextInput) Email() *TextInput { return t.InputType(InputTypeEmail) }

// Password hides what the user types, as [InputTypePassword] does. Its value
// still reaches the browser when the form fills or a hook sets it, so leave
// passwords out of [Form.FillUsing], and hash them with
// SubmitUsing or in the submit handler.
func (t *TextInput) Password() *TextInput { return t.InputType(InputTypePassword) }

// Revealable shows a button that reveals and hides what the user types while
// the input is an [InputTypePassword], which a disabled field disables: a
// bool, a callback, or an [Expression] the browser follows. Revealing changes only what the
// screen shows, so the value is as exposed as with [TextInput.Password]
// alone.
func (t *TextInput) Revealable[V bool | func(ctx *Context) (bool, error) | Expression[bool]](revealable V) *TextInput {
	t.revealable = NewProp[bool](revealable)

	return t
}

// Tel accepts only phone numbers, as [InputTypeTel] does.
func (t *TextInput) Tel() *TextInput { return t.InputType(InputTypeTel) }

// URL accepts only http and https URLs, as [InputTypeURL] does.
func (t *TextInput) URL() *TextInput { return t.InputType(InputTypeURL) }

// Default sets the value the input starts with when the form has none:
// a string, or a callback that works it out from ctx, such as from the
// user's settings.
func (t *TextInput) Default[V string | func(ctx *Context) (string, error) | Expression[string]](value V) *TextInput {
	t.value = NewProp[string](value)

	return t
}

// Placeholder sets the text shown in the empty input: a string, a
// callback that works it out from ctx each time the form renders, or an
// [Expression] the browser follows. An empty text shows none.
func (t *TextInput) Placeholder[V string | func(ctx *Context) (string, error) | Expression[string]](placeholder V) *TextInput {
	t.placeholder = NewProp[string](placeholder)

	return t
}

// Prefix shows text before the input, such as https://, and takes what
// Placeholder takes.
func (t *TextInput) Prefix[V string | func(ctx *Context) (string, error) | Expression[string]](prefix V) *TextInput {
	t.prefix = NewProp[string](prefix)

	return t
}

// Suffix shows text after the input, such as a unit, and takes what
// Placeholder takes.
func (t *TextInput) Suffix[V string | func(ctx *Context) (string, error) | Expression[string]](suffix V) *TextInput {
	t.suffix = NewProp[string](suffix)

	return t
}

// MaxLength sets the most characters the input accepts, which it also
// validates: an int, a callback, or an [Expression] the browser follows. 0 means
// no limit.
func (t *TextInput) MaxLength[V int | func(ctx *Context) (int, error) | Expression[int]](length V) *TextInput {
	t.maxLength = NewProp[int](length)

	return t
}

// Datalist suggests values as the user types, such as
// []string{"BMW", "Ford", "Toyota"}: a list, a callback that works it out
// from ctx each time the form renders, or an [Expression] the browser follows. The
// user can still type any other value, and the suggestions aren't
// validated; use a [Select] to limit the value to a list.
func (t *TextInput) Datalist[V []string | func(ctx *Context) ([]string, error) | Expression[[]string]](values V) *TextInput {
	t.datalist = NewProp[[]string](values)
	if fixedValues, ok := any(values).([]string); ok {
		t.datalist = fixed(slices.Clone(fixedValues))
	}

	return t
}

// DefaultState returns the value Default sets.
func (t *TextInput) DefaultState(ctx *Context) (any, error) {
	return t.value.resolve(ctx, ctx.State)
}

// BrowserState converts filled numbers and bools to text.
func (t *TextInput) BrowserState(_ *Context, value any) (any, error) {
	return textOf(value), nil
}

// SubmittedState submits an empty value as nil, whether or not the app
// converts empty strings itself.
func (t *TextInput) SubmittedState(_ *Context, value any) (any, error) {
	if value == "" {
		return nil, nil
	}

	return value, nil
}

// ValidateState checks the value is text within MaxLength, and an email
// address, phone number or URL for those input types.
func (t *TextInput) ValidateState(ctx *Context, value any, field ResolvedField) (string, error) {
	text, ok := value.(string)
	if !ok && value != nil {
		return field.ValidationMessage("string", "The :attribute field must be a string."), nil
	}

	if strings.TrimSpace(text) == "" {
		return field.RequiredError(nil), nil
	}

	maxLength, err := t.maxLength.resolve(ctx, ctx.State)
	if err != nil {
		return "", err
	}

	if maxLength > 0 && len([]rune(text)) > maxLength {
		message := field.ValidationMessage("max_length", "The :attribute field must not be greater than :max characters.")

		return strings.ReplaceAll(message, ":max", strconv.Itoa(maxLength)), nil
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
		return field.ValidationMessage(string(inputType), "The :attribute field "+message+"."), nil
	}

	return "", nil
}

// Props returns the input's type, placeholder, prefix, suffix, maximum
// length, datalist and whether it's revealable, which the form resolves for
// its state.
func (t *TextInput) Props(*Context, ResolvedField) (any, error) {
	return map[string]any{
		"type":        MapProp(t.inputType, func(inputType InputType) any { return inputType.known() }),
		"placeholder": MapProp(t.placeholder, textOrNull),
		"prefix":      MapProp(t.prefix, textOrNull),
		"suffix":      MapProp(t.suffix, textOrNull),
		"maxLength":   MapProp(t.maxLength, positiveOrNull),
		"datalist":    MapProp(t.datalist, listOrEmpty),
		"revealable":  t.revealable,
	}, nil
}

// listOrEmpty returns values, or an empty list for nil, as the browser
// receives no suggestions.
func listOrEmpty(values []string) any {
	if values == nil {
		return []string{}
	}

	return values
}

// textOrNull returns text, or nil when it's empty, as the browser receives
// an unset text.
func textOrNull(text string) any {
	if text == "" {
		return nil
	}

	return text
}

// positiveOrNull returns number, or nil when it isn't positive, as the
// browser receives no limit.
func positiveOrNull(number int) any {
	if number <= 0 {
		return nil
	}

	return number
}

package forms

import (
	"cmp"
	"context"
	"encoding/json"
	"fmt"
	"maps"
	"math"
	"math/big"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/auth"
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
	// InputTypeNumeric is a number, which the browser steps through and the
	// submit handler receives as decimal text, such as "19.99", so it never
	// rounds through a float.
	InputTypeNumeric InputType = "numeric"
	// InputTypeInteger is a whole number, which the browser steps through and
	// the submit handler receives as a JSON integer.
	InputTypeInteger InputType = "integer"
)

// known returns the input type, or [InputTypeText] for one that isn't a
// constant here, which the browser can't show.
func (t InputType) known() InputType {
	switch t {
	case InputTypeEmail, InputTypePassword, InputTypeTel, InputTypeURL, InputTypeNumeric, InputTypeInteger:
		return t
	default:
		return InputTypeText
	}
}

// isNumber reports whether the input holds a number rather than text.
func (t InputType) isNumber() bool {
	return t == InputTypeNumeric || t == InputTypeInteger
}

const (
	// DefaultCopyMessage is the message shown after copying unless
	// [TextInput.CopyMessage] sets another.
	DefaultCopyMessage = "Copied"
	// DefaultTelRegex is the pattern an [InputTypeTel] input's value must
	// match unless [TextInput.TelRegex] replaces it: an optional `+`, an
	// optional bracketed area code, then digits, spaces, `-`, `.` and `/`.
	DefaultTelRegex = `^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r ./0-9]*$`
)

var defaultTelPattern = regexp.MustCompile(DefaultTelRegex)

// TextInput is a single-line text field.
type TextInput struct {
	filament.FieldBase[*TextInput]
	Affixes[*TextInput]

	inputType      filament.Prop[InputType]
	value          filament.Prop[string]
	placeholder    filament.Prop[string]
	length         filament.Prop[int]
	maxLength      filament.Prop[int]
	minLength      filament.Prop[int]
	inputMode      filament.Prop[string]
	autocomplete   filament.Prop[string]
	autocapitalize filament.Prop[string]
	readOnly       filament.Prop[bool]
	telRegex       filament.Prop[string]
	datalist       filament.Prop[[]string]
	revealable     filament.Prop[bool]
	copyable       filament.Prop[bool]
	copyMessage    filament.Prop[string]
	minValue       filament.Prop[*float64]
	maxValue       filament.Prop[*float64]
	step           filament.Prop[float64]
}

var _ filament.Field = (*TextInput)(nil)

// NewTextInput returns a text input for the form value name. Until
// [TextInput.Label] sets one, its label comes from the name: `site_name`
// is labelled "Site name".
func NewTextInput(name string) *TextInput {
	input := &TextInput{
		inputType:   filament.NewProp[InputType](InputTypeText),
		copyMessage: filament.NewProp[string](DefaultCopyMessage),
	}
	input.FieldBase = filament.NewFieldBase(input, "text-input", name)
	input.Affixes = NewAffixes(input)

	return input
}

// Type sets what the input holds, as [InputType] describes: an
// InputType, a callback that works it out from ctx each time the form renders
// and validates, or an [filament.Expression] the browser follows as the user changes the
// form, such as an email address or a phone number that another field
// chooses:
//
//	import (
//		"github.com/filamentphp/filament-laravel-go"
//		"github.com/filamentphp/filament-laravel-go/forms"
//	)
//
//	forms.NewTextInput("contact").
//		Type(filament.Switch(
//			filament.State("contact_by"),
//			forms.InputTypeEmail,
//			filament.Case("phone", forms.InputTypeTel),
//		))
func (t *TextInput) Type[V InputType | func(ctx *filament.Context) (InputType, error) | filament.Expression[InputType]](inputType V) *TextInput {
	t.inputType = filament.NewProp[InputType](inputType)

	return t
}

// Email accepts only email addresses, as [InputTypeEmail] does.
func (t *TextInput) Email() *TextInput { return t.Type(InputTypeEmail) }

// Password hides what the user types, as [InputTypePassword] does. Its value
// still reaches the browser when the form fills or a hook sets it, so leave
// passwords out of [Form.FillUsing], and hash them with
// SubmitUsing or in the submit handler.
func (t *TextInput) Password() *TextInput { return t.Type(InputTypePassword) }

// CurrentPassword requires the authenticated user's password, as
// auth.CurrentPassword does, such as to confirm a change to their email
// address. Without a signed-in user, it fails.
func (t *TextInput) CurrentPassword() *TextInput {
	return t.Rule(rule.Func(func(ctx context.Context, field validation.Field) error {
		// Without a signed-in user, or authentication on the route, no
		// password is correct.
		if auth.ID(ctx) == "" {
			return &validation.Failure{Rule: "current_password"}
		}

		return auth.CurrentPassword.Validate(ctx, field)
	}))
}

// IsNumeric reports whether the input is a numeric or integer input.
func (t *TextInput) IsNumeric(ctx *filament.Context) (bool, error) {
	inputType, err := t.inputType.Resolve(ctx)

	return inputType.isNumber(), err
}

// Revealable shows a button that reveals and hides what the user types while
// the input is an [InputTypePassword], which a disabled field disables: a
// bool, a callback, or an [filament.Expression] the browser follows. Revealing changes only what the
// screen shows, so the value is as exposed as with [TextInput.Password]
// alone.
func (t *TextInput) Revealable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](revealable V) *TextInput {
	t.revealable = filament.NewProp[bool](revealable)

	return t
}

// Copyable enables copying the displayed input text, excluding affixes.
// Disabled inputs and concealed passwords cannot be copied; read-only inputs can.
func (t *TextInput) Copyable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](copyable V) *TextInput {
	t.copyable = filament.NewProp[bool](copyable)

	return t
}

// CopyMessage sets the visible, politely announced success message,
// [DefaultCopyMessage] by default or when it's empty: a string, a callback,
// or an [filament.Expression].
func (t *TextInput) CopyMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *TextInput {
	t.copyMessage = filament.NewProp[string](message)

	return t
}

// Tel accepts only phone numbers, as [InputTypeTel] does.
func (t *TextInput) Tel() *TextInput { return t.Type(InputTypeTel) }

// URL accepts only http and https URLs, as [InputTypeURL] does.
func (t *TextInput) URL() *TextInput { return t.Type(InputTypeURL) }

// Numeric accepts only numbers, as [InputTypeNumeric] does, including any
// decimal until Step sets how far it steps, such as Step(0.01) for an amount
// of money.
func (t *TextInput) Numeric() *TextInput { return t.Type(InputTypeNumeric) }

// Integer accepts only whole numbers, as [InputTypeInteger] does.
func (t *TextInput) Integer() *TextInput { return t.Type(InputTypeInteger) }

// MinValue sets the lowest number a numeric or integer input accepts, which
// it also validates: a number, a callback returning a float64 or a *float64
// (nil for no minimum), or an [filament.Expression] the browser follows.
// Steps count from it.
func (t *TextInput) MinValue[V int | float64 | func(ctx *filament.Context) (float64, error) | func(ctx *filament.Context) (*float64, error) | filament.Expression[float64]](min V) *TextInput {
	t.minValue = optionalNumber(min)

	return t
}

// MaxValue sets the highest number a numeric or integer input accepts, and
// takes what MinValue takes.
func (t *TextInput) MaxValue[V int | float64 | func(ctx *filament.Context) (float64, error) | func(ctx *filament.Context) (*float64, error) | filament.Expression[float64]](max V) *TextInput {
	t.maxValue = optionalNumber(max)

	return t
}

// Step sets how far a numeric or integer input steps, counted from MinValue,
// or from 0 without one: a number, a callback, or an [filament.Expression]
// the browser follows. The value must land on a step. Without one, or with
// one that isn't positive, a numeric input takes any decimal and an integer
// input any integer.
func (t *TextInput) Step[V int | float64 | func(ctx *filament.Context) (float64, error) | filament.Expression[float64]](step V) *TextInput {
	switch step := any(step).(type) {
	case int:
		t.step = filament.NewProp[float64](float64(step))
	default:
		t.step = filament.NewProp[float64](step)
	}

	return t
}

// optionalNumber returns the setting that MinValue and MaxValue take.
func optionalNumber(value any) filament.Prop[*float64] {
	switch value := value.(type) {
	case int:
		number := float64(value)

		return filament.NewProp[*float64](&number)
	case float64:
		return filament.NewProp[*float64](&value)
	case func(ctx *filament.Context) (*float64, error):
		return filament.NewProp[*float64](value)
	case func(ctx *filament.Context) (float64, error):
		return filament.NewProp[*float64](func(ctx *filament.Context) (*float64, error) {
			number, err := value(ctx)

			return &number, err
		})
	case filament.Expression[float64]:
		return filament.NewProp[*float64](filament.Expression[*float64](value))
	}

	panic(fmt.Sprintf("filament: a number setting doesn't take a %T", value))
}

// Default sets the value the input starts with when the form has none:
// a string, or a callback that works it out from ctx, such as from the
// user's settings. A numeric or integer input reads it as a number, such
// as "1".
func (t *TextInput) Default[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](value V) *TextInput {
	t.value = filament.NewProp[string](value)

	return t
}

// Placeholder sets the text shown in the empty input: a string, a
// callback that works it out from ctx each time the form renders, or an
// [filament.Expression] the browser follows. An empty text shows none.
func (t *TextInput) Placeholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) *TextInput {
	t.placeholder = filament.NewProp[string](placeholder)

	return t
}

// Length sets the exact number of characters the input needs, which it also
// validates, or of digits for a numeric or integer input: an int, a callback,
// or an [filament.Expression] the browser follows. It sets MaxLength and
// MinLength too, and a length that isn't positive sets no limit.
func (t *TextInput) Length[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](length V) *TextInput {
	t.length = filament.NewProp[int](length)
	t.maxLength = t.length
	t.minLength = t.length

	return t
}

// MaxLength sets the most characters the input accepts, which it also
// validates, or the most digits for a numeric or integer input: an int, a
// callback, or an [filament.Expression] the browser follows. A length that
// isn't positive sets no limit.
func (t *TextInput) MaxLength[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](length V) *TextInput {
	t.maxLength = filament.NewProp[int](length)

	return t
}

// MinLength sets the fewest characters the input needs, which it also
// validates, or the fewest digits for a numeric or integer input, and takes
// what MaxLength takes.
func (t *TextInput) MinLength[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](length V) *TextInput {
	t.minLength = filament.NewProp[int](length)

	return t
}

// InputMode sets the input's `inputmode` attribute, which chooses the
// keyboard on phones, such as "decimal": a string, a callback, or an
// [filament.Expression] the browser follows. An empty text leaves the type's
// own keyboard.
func (t *TextInput) InputMode[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](mode V) *TextInput {
	t.inputMode = filament.NewProp[string](mode)

	return t
}

// Autocomplete sets the input's `autocomplete` attribute, such as "off",
// "on" or "one-time-code": a string, a callback, or an
// [filament.Expression] the browser follows. An empty text leaves it to the
// browser.
func (t *TextInput) Autocomplete[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](autocomplete V) *TextInput {
	t.autocomplete = filament.NewProp[string](autocomplete)

	return t
}

// Autocapitalize sets the input's `autocapitalize` attribute, such as "off",
// "on" or "words", and takes what Autocomplete takes.
func (t *TextInput) Autocapitalize[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](autocapitalize V) *TextInput {
	t.autocapitalize = filament.NewProp[string](autocapitalize)

	return t
}

// ReadOnly lets the user focus and copy the value but not change it, which
// the form still submits: a bool, a callback, or an [filament.Expression]
// the browser follows.
func (t *TextInput) ReadOnly[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](readOnly V) *TextInput {
	t.readOnly = filament.NewProp[bool](readOnly)

	return t
}

// TelRegex replaces the pattern an [InputTypeTel] input's value must match,
// [DefaultTelRegex] by default or when it's empty, which the server checks:
// an RE2 pattern, such as `^[0-9]+$`, or a callback that works it out from
// ctx each time the form submits. An invalid fixed pattern fails the
// panel's startup check, and one from a callback fails the request.
func (t *TextInput) TelRegex[V string | func(ctx *filament.Context) (string, error)](regex V) *TextInput {
	t.telRegex = filament.NewProp[string](regex)

	return t
}

// Validate reports a fixed TelRegex that isn't a valid RE2 pattern.
func (t *TextInput) Validate() error {
	if regex, fixed := t.telRegex.Value(); fixed && regex != "" {
		if _, err := regexp.Compile(regex); err != nil {
			return joinProblems([]string{fmt.Sprintf("its TelRegex isn't a valid RE2 pattern: %v", err)})
		}
	}

	return nil
}

// Datalist suggests values as the user types, such as
// []string{"BMW", "Ford", "Toyota"}: a list, a callback that works it out
// from ctx each time the form renders, or an [filament.Expression] the browser follows. The
// user can still type any other value, and the suggestions aren't
// validated; use a [Select] to limit the value to a list.
func (t *TextInput) Datalist[V []string | func(ctx *filament.Context) ([]string, error) | filament.Expression[[]string]](values V) *TextInput {
	t.datalist = filament.NewProp[[]string](values)
	if fixedValues, ok := any(values).([]string); ok {
		t.datalist = filament.NewProp[[]string](slices.Clone(fixedValues))
	}

	return t
}

// ActionInputConstraints is the field provider hook for InputDefaults, which
// checks shared settings and fills in Required. Return the receiver and fixed
// type and length constraints, or nil as the owner for unsupported settings.
// Returning the receiver keeps wrappers from inheriting these constraints.
func (t *TextInput) ActionInputConstraints() (filament.Field, filament.ActionInput) {
	inputType, fixedType := t.inputType.Value()
	readOnly, fixedReadOnly := t.readOnly.Value()
	length, fixedLength := t.length.Value()
	minimum, fixedMinimum := t.minLength.Value()
	maximum, fixedMaximum := t.maxLength.Value()
	if !fixedType || inputType != InputTypeText || !fixedReadOnly || readOnly || !fixedLength || !fixedMinimum || !fixedMaximum {
		return nil, filament.ActionInput{}
	}
	if length > 0 {
		minimum, maximum = length, length
	}

	return t, filament.ActionInput{Type: "string", MinLength: max(0, minimum), MaxLength: max(0, maximum)}
}

// LocalItemSupport requires a fixed conversion and default for new items.
func (t *TextInput) LocalItemSupport() filament.LocalItemSupport {
	if filament.HasCallbacks(t.inputType, t.placeholder, t.length, t.maxLength, t.minLength, t.inputMode, t.autocomplete,
		t.autocapitalize, t.readOnly, t.telRegex, t.datalist, t.revealable, t.copyable, t.copyMessage, t.minValue, t.maxValue, t.step) || t.HasAffixCallbacks() {
		return filament.LocalItemSupport{}
	}
	_, fixedType := t.inputType.Value()
	_, fixedDefault := t.value.Value()

	return filament.LocalItemSupport{Component: t, FixedDefault: fixedType && fixedDefault}
}

// DefaultState returns the value Default sets in its browser representation.
func (t *TextInput) DefaultState(ctx *filament.Context) (any, error) {
	value, err := t.value.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return t.browserValue(ctx, value)
}

// BrowserState converts filled numbers and bools to text, or, for a numeric
// or integer input, filled text such as "19.99" to a number unless the
// field needs to clean it first.
func (t *TextInput) BrowserState(ctx *filament.Context, value any) (any, error) {
	return t.browserValue(ctx, value)
}

func (t *TextInput) browserValue(ctx *filament.Context, value any) (any, error) {
	inputType, err := t.inputType.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	if inputType.isNumber() {
		if t.HasStateCleanup() {
			return value, nil
		}

		return numberOf(value), nil
	}

	return textOf(value), nil
}

// SubmittedState submits an empty value as nil, whether or not the app
// converts empty strings itself. A numeric input
// submits its number as decimal text, such as "19.99", and an integer input
// as an int64.
func (t *TextInput) SubmittedState(ctx *filament.Context, value any) (any, error) {
	inputType, err := t.inputType.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	if value == "" {
		return nil, nil
	}

	if inputType.isNumber() {
		if float, ok := t.numberValue(value); ok {
			if inputType == InputTypeInteger {
				// An item action can compare an unvalidated sibling.
				if float != math.Trunc(float) || math.Abs(float) > wire.MaxSafeInteger {
					return value, nil
				}

				return int64(float), nil
			}

			return formatNumber(float), nil
		}
	}

	return value, nil
}

// ValidateState checks the cleaned value is text within the
// length settings, and an email address, phone number or URL for those input
// types.
func (t *TextInput) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	inputType, err := t.inputType.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if inputType.isNumber() {
		return t.validateNumber(ctx, value, field, inputType)
	}

	var phonePattern *regexp.Regexp
	if inputType == InputTypeTel {
		phonePattern, err = t.telPattern(ctx, field)
		if err != nil {
			return "", err
		}
	}

	text, ok := value.(string)
	if !ok && value != nil {
		return field.ValidationMessage("string", "The :attribute field must be a string."), nil
	}

	if strings.TrimSpace(text) == "" {
		return field.RequiredError(nil), nil
	}

	if message, err := t.validateLength(ctx, field, len([]rune(text)), true, false); message != "" || err != nil {
		return message, err
	}

	if phonePattern != nil && !phonePattern.MatchString(text) {
		return field.ValidationMessage("regex", "The :attribute field must be a valid phone number."), nil
	}

	// Laravel's own rules, so Filament accepts the values an app's rules do.
	var (
		check      rule.Check
		constraint string
		message    string
	)

	switch inputType {
	case InputTypeEmail:
		check, constraint, message = rule.Email, "email", "must be a valid email address"
	case InputTypeURL:
		check, constraint, message = rule.URLSchemes("http", "https"), "url", "must be a valid URL"
	default:
		return "", nil
	}

	if check.Validate(ctx, validation.Field{Value: text}) != nil {
		return field.ValidationMessage(constraint, "The :attribute field "+message+"."), nil
	}

	return "", nil
}

// Props returns the input's type, placeholder, prefix, suffix, lengths,
// keyboard and autofill attributes, datalist and whether it's read-only or
// revealable, which the form resolves for its state.
func (t *TextInput) Props(*filament.Context, filament.ResolvedField) (any, error) {
	props := map[string]any{
		"type":           filament.MapProp(t.inputType, func(inputType InputType) any { return inputType.known() }),
		"placeholder":    filament.MapProp(t.placeholder, wire.TextOrNull),
		"maxLength":      filament.MapProp(t.maxLength, positiveOrNull),
		"minLength":      filament.MapProp(t.minLength, positiveOrNull),
		"inputMode":      filament.MapProp(t.inputMode, wire.TextOrNull),
		"autocomplete":   filament.MapProp(t.autocomplete, wire.TextOrNull),
		"autocapitalize": filament.MapProp(t.autocapitalize, wire.TextOrNull),
		"readOnly":       t.readOnly,
		"datalist":       filament.MapProp(t.datalist, listOrEmpty),
		"revealable":     t.revealable,
		"copyable":       t.copyable,
		"copyMessage":    filament.MapProp(t.copyMessage, func(message string) any { return cmp.Or(message, DefaultCopyMessage) }),
		"minValue":       t.minValue,
		"maxValue":       t.maxValue,
		"step":           filament.MapProp(t.step, positiveStepOrNull),
	}
	if t.HasStateCleanup() {
		props["hasStateCleanup"] = true
	}
	maps.Copy(props, t.AffixProps())

	return props, nil
}

// listOrEmpty returns values, or an empty list for nil, as the browser
// receives no suggestions.
func listOrEmpty(values []string) any {
	if values == nil {
		return []string{}
	}

	return values
}

// validateNumber returns the validation message for the value of a numeric
// or integer input, or "".
func (t *TextInput) validateNumber(ctx *filament.Context, value any, field filament.ResolvedField, inputType InputType) (string, error) {
	if value == nil || value == "" && t.HasStateCleanup() {
		return field.RequiredError(nil), nil
	}

	float, ok := t.numberValue(value)
	if !ok || math.IsInf(float, 0) || math.IsNaN(float) {
		return field.ValidationMessage("numeric", "The :attribute field must be a number."), nil
	}

	if inputType == InputTypeInteger {
		if float != math.Trunc(float) {
			return field.ValidationMessage("integer", "The :attribute field must be an integer."), nil
		}

		if math.Abs(float) > wire.MaxSafeInteger {
			return strings.NewReplacer(":min", "-"+formatNumber(wire.MaxSafeInteger), ":max", formatNumber(wire.MaxSafeInteger)).
				Replace(field.ValidationMessage("between", "The :attribute field must be between :min and :max.")), nil
		}
	} else if significantDigits(float) > maxSignificantDigits {
		return strings.ReplaceAll(
			field.ValidationMessage("significant_digits", "The :attribute field must not have more than :max significant digits."),
			":max", strconv.Itoa(maxSignificantDigits),
		), nil
	}

	min, err := t.minValue.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if min != nil && float < *min {
		return strings.ReplaceAll(field.ValidationMessage("min", "The :attribute field must be at least :min."), ":min", formatNumber(*min)), nil
	}

	max, err := t.maxValue.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if max != nil && float > *max {
		return strings.ReplaceAll(field.ValidationMessage("max", "The :attribute field must not be greater than :max."), ":max", formatNumber(*max)), nil
	}

	step, err := t.step.Resolve(ctx)
	if err != nil {
		return "", err
	}

	base := 0.0
	if min != nil {
		base = *min
	}

	if positiveStepOrNull(step) != nil && !onStep(float, base, step) {
		fallback := "The :attribute field must be a multiple of :value."
		if base != 0 {
			fallback = "The :attribute field must be :min plus a multiple of :value."
		}

		// `:value` is the step, as in Laravel's `multiple_of` message, so one
		// message suits MultipleOf too.
		return strings.NewReplacer(":value", formatNumber(step), ":step", formatNumber(step), ":min", formatNumber(base)).
			Replace(field.ValidationMessage("multiple_of", fallback)), nil
	}

	// Laravel's digits rules accept only a number written with digits alone.
	digits := formatNumber(float)
	if !isDecimal(digits) || strings.ContainsAny(digits, "-.") {
		digits = ""
	}

	return t.validateLength(ctx, field, len(digits), digits != "", true)
}

// validateLength returns the validation message for a value of count
// characters, or of count digits for a number, which counts only when
// counted is true, or "". Length checks the exact length, and otherwise
// MaxLength and MinLength each check theirs.
func (t *TextInput) validateLength(ctx *filament.Context, field filament.ResolvedField, count int, counted, isNumber bool) (string, error) {
	length, err := t.length.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if length > 0 {
		if counted && count == length {
			return "", nil
		}

		if isNumber {
			return strings.ReplaceAll(field.ValidationMessage("digits", "The :attribute field must be :digits digits."), ":digits", strconv.Itoa(length)), nil
		}

		return strings.ReplaceAll(field.ValidationMessage("size", "The :attribute field must be :size characters."), ":size", strconv.Itoa(length)), nil
	}

	maxLength, err := t.maxLength.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if maxLength > 0 && (!counted || count > maxLength) {
		message := field.ValidationMessage("max", "The :attribute field must not be greater than :max characters.")
		if isNumber {
			message = field.ValidationMessage("max_digits", "The :attribute field must not have more than :max digits.")
		}

		return strings.ReplaceAll(message, ":max", strconv.Itoa(maxLength)), nil
	}

	minLength, err := t.minLength.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if minLength > 0 && (!counted || count < minLength) {
		message := field.ValidationMessage("min", "The :attribute field must be at least :min characters.")
		if isNumber {
			message = field.ValidationMessage("min_digits", "The :attribute field must have at least :min digits.")
		}

		return strings.ReplaceAll(message, ":min", strconv.Itoa(minLength)), nil
	}

	return "", nil
}

func (t *TextInput) telPattern(ctx *filament.Context, field filament.ResolvedField) (*regexp.Regexp, error) {
	regex, err := t.telRegex.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if regex == "" {
		return defaultTelPattern, nil
	}

	pattern, err := regexp.Compile(regex)
	if err != nil {
		return nil, fmt.Errorf("filament: the TelRegex of the field %q isn't a valid RE2 pattern: %w", field.StatePath(), err)
	}

	return pattern, nil
}

func (t *TextInput) numberValue(value any) (float64, bool) {
	switch value := value.(type) {
	case float64:
		return value, true
	case json.Number:
		float, err := value.Float64()

		return float, err == nil
	case string:
		text := strings.TrimSpace(value)
		if !t.HasStateCleanup() || !isDecimal(text) {
			return 0, false
		}
		float, err := strconv.ParseFloat(text, 64)
		if err != nil {
			return 0, false
		}

		// Reject rounded amounts, ignoring only insignificant leading and fractional zeros.
		if strings.Contains(text, ".") {
			text = strings.TrimSuffix(strings.TrimRight(text, "0"), ".")
		}

		return float, strings.TrimLeft(text, "-0") == strings.TrimLeft(formatNumber(float), "-0")
	}

	return 0, false
}

// maxSignificantDigits is the most significant digits a numeric input's
// value may have, which the browser holds exactly.
const maxSignificantDigits = 15

// formatNumber returns number as the shortest decimal text that reads back as
// it, without an exponent, as Rust writes it too.
func formatNumber(number float64) string {
	return strconv.FormatFloat(number, 'f', -1, 64)
}

// significantDigits returns how many significant digits number has, written
// as formatNumber writes it.
func significantDigits(number float64) int {
	digits := strings.ReplaceAll(formatNumber(math.Abs(number)), ".", "")

	return max(len(strings.Trim(digits, "0")), 1)
}

// onStep compares decimal values, so the tolerance cannot grow to accept off-step numbers.
func onStep(number, base, step float64) bool {
	value, valueOK := new(big.Rat).SetString(formatNumber(number))
	minimum, minimumOK := new(big.Rat).SetString(formatNumber(base))
	increment, incrementOK := new(big.Rat).SetString(formatNumber(step))
	if !valueOK || !minimumOK || !incrementOK {
		return false
	}

	return value.Quo(value.Sub(value, minimum), increment).IsInt()
}

// positiveStepOrNull returns step, or nil when it isn't positive, as the
// input then has no step.
func positiveStepOrNull(step float64) any {
	if step > 0 && !math.IsInf(step, 0) {
		return step
	}

	return nil
}

// numberOf returns a filled value as the number a numeric or integer input
// holds: a number stays one, decimal text such as "-19.99" becomes one, and
// empty text becomes nil. Anything else is unchanged, so it fails
// validation.
func numberOf(value any) any {
	text, ok := value.(string)
	if !ok {
		return value
	}

	text = strings.TrimSpace(text)
	if text == "" {
		return nil
	}

	if !isDecimal(text) {
		return value
	}

	if whole, err := strconv.ParseInt(text, 10, 64); err == nil {
		return json.Number(strconv.FormatInt(whole, 10))
	}

	float, err := strconv.ParseFloat(text, 64)
	if err != nil || math.IsInf(float, 0) {
		return value
	}

	return json.Number(formatNumber(float))
}

// isDecimal reports whether text is a plain decimal number: an optional `-`,
// digits, and optionally `.` and more digits.
func isDecimal(text string) bool {
	digits := strings.TrimPrefix(text, "-")
	whole, fraction, hasFraction := strings.Cut(digits, ".")

	allDigits := func(part string) bool {
		if part == "" {
			return false
		}

		for _, character := range part {
			if character < '0' || character > '9' {
				return false
			}
		}

		return true
	}

	return allDigits(whole) && (!hasFraction || allDigits(fraction))
}

// positiveOrNull returns number, or nil when it isn't positive, as the
// browser receives no limit.
func positiveOrNull(number int) any {
	if number <= 0 {
		return nil
	}

	return number
}

// textOf returns a filled number or bool as the
// text the frontend sends for it, and any other value as it is.
func textOf(value any) any {
	switch value := value.(type) {
	case json.Number:
		return value.String()
	case bool:
		return strconv.FormatBool(value)
	}

	return value
}

package forms

import (
	"encoding/json"
	"fmt"
	"maps"
	"math"
	"math/big"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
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

// telCheck accepts a phone number: an optional `+`, an optional bracketed
// area code, then digits, spaces, `-`, `.` and `/`.
var telCheck = rule.Regex(`^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r ./0-9]*$`)

// TextInput is a single-line text field.
type TextInput struct {
	filament.FieldBase[*TextInput]
	Affixes[*TextInput]

	inputType           filament.Prop[InputType]
	value               filament.Prop[string]
	placeholder         filament.Prop[string]
	minLength           filament.Prop[int]
	maxLength           filament.Prop[int]
	datalist            filament.Prop[[]string]
	revealable          filament.Prop[bool]
	copyable            filament.Prop[bool]
	copyMessage         filament.Prop[string]
	copyMessageDuration filament.Prop[float64]
	minValue            filament.Prop[*float64]
	maxValue            filament.Prop[*float64]
	step                filament.Prop[float64]
}

var _ filament.Field = (*TextInput)(nil)

// NewTextInput returns a text input for the form value name. Until
// [TextInput.Label] sets one, its label comes from the name: `site_name`
// is labelled "Site name".
func NewTextInput(name string) *TextInput {
	input := &TextInput{
		inputType:           filament.NewProp[InputType](InputTypeText),
		step:                filament.NewProp[float64](1.0),
		copyMessage:         filament.NewProp[string](""),
		copyMessageDuration: filament.NewProp[float64](2000.0),
	}
	input.FieldBase = filament.NewFieldBase(input, "text-input", name)
	input.Affixes = NewAffixes(input)

	return input
}

// InputType sets what the input holds, as [InputType] describes: an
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
//		InputType(filament.Switch(
//			filament.State("contact_by"),
//			forms.InputTypeEmail,
//			filament.Case("phone", forms.InputTypeTel),
//		))
func (t *TextInput) InputType[V InputType | func(ctx *filament.Context) (InputType, error) | filament.Expression[InputType]](inputType V) *TextInput {
	t.inputType = filament.NewProp[InputType](inputType)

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

// CopyMessage sets the visible, politely announced success message. The UI says
// "Copied!" by default.
func (t *TextInput) CopyMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *TextInput {
	t.copyMessage = filament.NewProp[string](message)

	return t
}

// CopyMessageDuration sets how long the success message remains visible in
// milliseconds, 2000 by default: a number, a callback, or an [filament.Expression].
func (t *TextInput) CopyMessageDuration[V int | float64 | func(ctx *filament.Context) (float64, error) | filament.Expression[float64]](duration V) *TextInput {
	switch duration := any(duration).(type) {
	case int:
		t.copyMessageDuration = filament.NewProp[float64](float64(duration))
	default:
		t.copyMessageDuration = filament.NewProp[float64](duration)
	}

	return t
}

// Tel accepts only phone numbers, as [InputTypeTel] does.
func (t *TextInput) Tel() *TextInput { return t.InputType(InputTypeTel) }

// URL accepts only http and https URLs, as [InputTypeURL] does.
func (t *TextInput) URL() *TextInput { return t.InputType(InputTypeURL) }

// Numeric accepts only numbers, as [InputTypeNumeric] does. The browser
// steps by Step, which is 1 until you set it, so set it for decimals, such
// as Step(0.01) for an amount of money.
func (t *TextInput) Numeric() *TextInput { return t.InputType(InputTypeNumeric) }

// Integer accepts only whole numbers, as [InputTypeInteger] does.
func (t *TextInput) Integer() *TextInput { return t.InputType(InputTypeInteger) }

// MinValue sets the lowest number a numeric or integer input accepts, which
// it also validates: a number, a callback that returns a number or nil for no
// minimum, or an [filament.Expression] the browser follows. Steps count from it.
func (t *TextInput) MinValue[V int | float64 | func(ctx *filament.Context) (*float64, error) | filament.Expression[float64]](min V) *TextInput {
	t.minValue = optionalNumber(min)

	return t
}

// MaxValue sets the highest number a numeric or integer input accepts, and
// takes what MinValue takes.
func (t *TextInput) MaxValue[V int | float64 | func(ctx *filament.Context) (*float64, error) | filament.Expression[float64]](max V) *TextInput {
	t.maxValue = optionalNumber(max)

	return t
}

// Step sets how far a numeric or integer input steps, 1 by default, counted
// from MinValue, or from 0 without one: a number, a callback, or an [filament.Expression]
// the browser follows. The value must land on a step, and a step that isn't
// positive counts as 1.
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

// MaxLength sets the most characters the input accepts, which it also
// validates: an int, a callback, or an [filament.Expression] the browser follows. 0 means
// no limit.
func (t *TextInput) MaxLength[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](length V) *TextInput {
	t.maxLength = filament.NewProp[int](length)

	return t
}

// Length requires a filled value to have exactly this many characters,
// setting both MinLength and MaxLength.
func (t *TextInput) Length[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](length V) *TextInput {
	t.MinLength(length)

	return t.MaxLength(length)
}

// MinLength sets the fewest characters a filled value may have: an int, a
// callback, or an [filament.Expression] the browser follows. An empty value is only
// rejected when the field is required. 0 means no minimum.
func (t *TextInput) MinLength[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](length V) *TextInput {
	t.minLength = filament.NewProp[int](length)

	return t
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

// LocalItemSupport requires a fixed conversion and default for new items.
func (t *TextInput) LocalItemSupport() filament.LocalItemSupport {
	if filament.HasCallbacks(t.inputType, t.placeholder, t.minLength, t.maxLength, t.datalist,
		t.revealable, t.copyable, t.copyMessage, t.copyMessageDuration, t.minValue, t.maxValue, t.step) || t.HasAffixCallbacks() {
		return filament.LocalItemSupport{}
	}
	_, fixedType := t.inputType.Value()
	_, fixedDefault := t.value.Value()

	return filament.LocalItemSupport{Component: t, FixedDefault: fixedType && fixedDefault}
}

// DefaultState returns the value Default sets, as a number for a numeric
// or integer input.
func (t *TextInput) DefaultState(ctx *filament.Context) (any, error) {
	value, err := t.value.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return t.browserValue(ctx, value)
}

// BrowserState converts filled numbers and bools to text, or, for a numeric
// or integer input, filled text such as "19.99" to a number.
func (t *TextInput) BrowserState(ctx *filament.Context, value any) (any, error) {
	return t.browserValue(ctx, value)
}

func (t *TextInput) browserValue(ctx *filament.Context, value any) (any, error) {
	inputType, err := t.inputType.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	if inputType.isNumber() {
		return numberOf(value), nil
	}

	return textOf(value), nil
}

// SubmittedState submits an empty value as nil, whether or not the app
// converts empty strings itself. A numeric input submits its number as
// decimal text, such as "19.99", and an integer input as an int64.
func (t *TextInput) SubmittedState(ctx *filament.Context, value any) (any, error) {
	inputType, err := t.inputType.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	if float, ok := numberValue(value); ok && inputType.isNumber() {
		if inputType == InputTypeInteger {
			return int64(float), nil
		}

		return formatNumber(float), nil
	}

	if value == "" {
		return nil, nil
	}

	return value, nil
}

// ValidateState checks the value is text within MaxLength, and an email
// address, phone number or URL for those input types.
func (t *TextInput) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	inputType, err := t.inputType.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if inputType.isNumber() {
		return t.validateNumber(ctx, value, field, inputType)
	}

	text, ok := value.(string)
	if !ok && value != nil {
		return field.ValidationMessage("string", "The :attribute field must be a string."), nil
	}

	if strings.TrimSpace(text) == "" {
		return field.RequiredError(nil), nil
	}

	minLength, err := t.minLength.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if minLength > 0 && len([]rune(text)) < minLength {
		message := field.ValidationMessage("min_length", "The :attribute field must be at least :min characters.")

		return strings.ReplaceAll(message, ":min", strconv.Itoa(minLength)), nil
	}

	maxLength, err := t.maxLength.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if maxLength > 0 && len([]rune(text)) > maxLength {
		message := field.ValidationMessage("max_length", "The :attribute field must not be greater than :max characters.")

		return strings.ReplaceAll(message, ":max", strconv.Itoa(maxLength)), nil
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
func (t *TextInput) Props(*filament.Context, filament.ResolvedField) (any, error) {
	props := map[string]any{
		"type":                filament.MapProp(t.inputType, func(inputType InputType) any { return inputType.known() }),
		"placeholder":         filament.MapProp(t.placeholder, wire.TextOrNull),
		"minLength":           filament.MapProp(t.minLength, positiveOrNull),
		"maxLength":           filament.MapProp(t.maxLength, positiveOrNull),
		"datalist":            filament.MapProp(t.datalist, listOrEmpty),
		"revealable":          t.revealable,
		"copyable":            t.copyable,
		"copyMessage":         filament.MapProp(t.copyMessage, wire.TextOrNull),
		"copyMessageDuration": t.copyMessageDuration,
		"minValue":            t.minValue,
		"maxValue":            t.maxValue,
		"step":                filament.MapProp(t.step, func(step float64) any { return stepOrOne(step) }),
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
	if value == nil {
		return field.RequiredError(nil), nil
	}

	float, ok := numberValue(value)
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
		return strings.ReplaceAll(field.ValidationMessage("min_value", "The :attribute field must be at least :min."), ":min", formatNumber(*min)), nil
	}

	max, err := t.maxValue.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if max != nil && float > *max {
		return strings.ReplaceAll(field.ValidationMessage("max_value", "The :attribute field must not be greater than :max."), ":max", formatNumber(*max)), nil
	}

	step, err := t.step.Resolve(ctx)
	if err != nil {
		return "", err
	}

	step = stepOrOne(step)

	base := 0.0
	if min != nil {
		base = *min
	}

	if !onStep(float, base, step) {
		fallback := "The :attribute field must be a multiple of :step."
		if base != 0 {
			fallback = "The :attribute field must be :min plus a multiple of :step."
		}

		return strings.NewReplacer(":step", formatNumber(step), ":min", formatNumber(base)).
			Replace(field.ValidationMessage("step", fallback)), nil
	}

	return "", nil
}

// numberValue returns the value of a JSON number, which a request holds as a
// float64 and a filled value as a json.Number.
func numberValue(value any) (float64, bool) {
	switch value := value.(type) {
	case float64:
		return value, true
	case json.Number:
		float, err := value.Float64()

		return float, err == nil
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

// stepOrOne returns step, or 1 when it isn't positive.
func stepOrOne(step float64) float64 {
	if step > 0 && !math.IsInf(step, 0) {
		return step
	}

	return 1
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

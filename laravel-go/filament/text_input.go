package filament

import (
	"encoding/json"
	"fmt"
	"math"
	"math/big"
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
	// InputTypeSearch is a search term: any text, as InputTypeText holds,
	// which browsers may show with a button that clears it and phones with a
	// search key.
	InputTypeSearch InputType = "search"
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
	case InputTypeEmail, InputTypePassword, InputTypeSearch, InputTypeTel, InputTypeURL, InputTypeNumeric, InputTypeInteger:
		return t
	default:
		return InputTypeText
	}
}

// isNumber reports whether the input holds a number rather than text.
func (t InputType) isNumber() bool {
	return t == InputTypeNumeric || t == InputTypeInteger
}

// Autocapitalize is how a phone's keyboard capitalizes what the user types
// in a [TextInput], as the HTML autocapitalize attribute says. It changes only
// the keyboard: the user can still type any case, and the value isn't
// converted. "" leaves it to the browser.
type Autocapitalize string

const (
	// AutocapitalizeNone capitalizes no letter, such as for usernames and
	// codes.
	AutocapitalizeNone Autocapitalize = "none"
	// AutocapitalizeSentences capitalizes the first letter of each sentence.
	AutocapitalizeSentences Autocapitalize = "sentences"
	// AutocapitalizeWords capitalizes the first letter of each word, such as
	// for names.
	AutocapitalizeWords Autocapitalize = "words"
	// AutocapitalizeCharacters capitalizes every letter, such as for
	// references and postcodes.
	AutocapitalizeCharacters Autocapitalize = "characters"
)

// InputMode is which keyboard a phone shows for a [TextInput], as the HTML
// inputmode attribute says. It changes only the keyboard, never what the
// input accepts, so pair [InputModeNumeric] with validation when the value
// must be a number. "" leaves it to the input type.
type InputMode string

const (
	// InputModeNone shows no keyboard, for an input with its own way to enter
	// values.
	InputModeNone InputMode = "none"
	// InputModeText shows the usual keyboard for the user's language.
	InputModeText InputMode = "text"
	// InputModeDecimal shows digits and a decimal separator.
	InputModeDecimal InputMode = "decimal"
	// InputModeNumeric shows digits only, such as for a PIN or a one-time
	// code.
	InputModeNumeric InputMode = "numeric"
	// InputModeTel shows a phone keypad.
	InputModeTel InputMode = "tel"
	// InputModeSearch shows a keyboard with a search key.
	InputModeSearch InputMode = "search"
	// InputModeEmail shows a keyboard with `@` and `.`.
	InputModeEmail InputMode = "email"
	// InputModeURL shows a keyboard with `/` and `.`.
	InputModeURL InputMode = "url"
)

// knownOrNull returns value, or nil when it isn't one of known, such as "",
// as the browser receives a setting left to it.
func knownOrNull[T ~string](known ...T) func(T) any {
	return func(value T) any {
		if !slices.Contains(known, value) {
			return nil
		}

		return value
	}
}

// telCheck accepts a phone number: an optional `+`, an optional bracketed
// area code, then digits, spaces, `-`, `.` and `/`.
var telCheck = rule.Regex(`^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r ./0-9]*$`)

// TextInput is a single-line text field.
type TextInput struct {
	FieldBase[*TextInput]

	inputType      Prop[InputType]
	value          Prop[string]
	placeholder    Prop[string]
	prefix         Prop[string]
	suffix         Prop[string]
	maxLength      Prop[int]
	datalist       Prop[[]string]
	revealable     Prop[bool]
	minValue       Prop[*float64]
	maxValue       Prop[*float64]
	step           Prop[float64]
	readOnly       Prop[bool]
	autocomplete   Prop[string]
	autocapitalize Prop[Autocapitalize]
	inputMode      Prop[InputMode]
}

// NewTextInput returns a text input for the form value name. Until
// [TextInput.Label] sets one, its label comes from the name: `site_name`
// is labelled "Site name".
func NewTextInput(name string) *TextInput {
	input := &TextInput{inputType: fixed(InputTypeText), step: fixed(1.0)}
	input.FieldBase = NewFieldBase(input, "text-input", name)

	return input
}

// InputType sets what the input holds, as [InputType] describes: an
// InputType, a callback that works it out from ctx each time the form renders
// and validates, or an [Expression] the browser follows as the user changes the
// form, such as an email address or a phone number that another field
// chooses:
//
//	InputType(filament.Switch(filament.State("contact_by"), filament.InputTypeEmail,
//		filament.Case("phone", filament.InputTypeTel)))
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

// Numeric accepts only numbers, as [InputTypeNumeric] does. The browser
// steps by Step, which is 1 until you set it, so set it for decimals, such
// as Step(0.01) for an amount of money.
func (t *TextInput) Numeric() *TextInput { return t.InputType(InputTypeNumeric) }

// Integer accepts only whole numbers, as [InputTypeInteger] does.
func (t *TextInput) Integer() *TextInput { return t.InputType(InputTypeInteger) }

// MinValue sets the lowest number a numeric or integer input accepts, which
// it also validates: a number, a callback that returns a number or nil for no
// minimum, or an [Expression] the browser follows. Steps count from it.
func (t *TextInput) MinValue[V int | float64 | func(ctx *Context) (*float64, error) | Expression[float64]](min V) *TextInput {
	t.minValue = optionalNumber(min)

	return t
}

// MaxValue sets the highest number a numeric or integer input accepts, and
// takes what MinValue takes.
func (t *TextInput) MaxValue[V int | float64 | func(ctx *Context) (*float64, error) | Expression[float64]](max V) *TextInput {
	t.maxValue = optionalNumber(max)

	return t
}

// Step sets how far a numeric or integer input steps, 1 by default, counted
// from MinValue, or from 0 without one: a number, a callback, or an [Expression]
// the browser follows. The value must land on a step, and a step that isn't
// positive counts as 1.
func (t *TextInput) Step[V int | float64 | func(ctx *Context) (float64, error) | Expression[float64]](step V) *TextInput {
	switch step := any(step).(type) {
	case int:
		t.step = fixed(float64(step))
	default:
		t.step = NewProp[float64](step)
	}

	return t
}

// optionalNumber returns the setting that MinValue and MaxValue take.
func optionalNumber(value any) Prop[*float64] {
	switch value := value.(type) {
	case int:
		number := float64(value)

		return fixed(&number)
	case float64:
		return fixed(&value)
	case func(ctx *Context) (*float64, error):
		return Prop[*float64]{using: value}
	case Expression[float64]:
		return Prop[*float64]{expr: value.node}
	}

	panic(fmt.Sprintf("filament: a number setting doesn't take a %T", value))
}

// Default sets the value the input starts with when the form has none:
// a string, or a callback that works it out from ctx, such as from the
// user's settings. A numeric or integer input reads it as a number, such
// as "1".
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

// ReadOnly sets whether the user can focus and select the value but not
// change it: a bool, a callback, or an [Expression] the browser follows.
//
// Unlike Disabled, a read-only input still validates and submits the value
// the browser sends, which the user can change outside the page. It isn't
// authorization: use Disabled with a callback that checks the request when
// the value must stay as the server holds it.
func (t *TextInput) ReadOnly[V bool | func(ctx *Context) (bool, error) | Expression[bool]](readOnly V) *TextInput {
	t.readOnly = NewProp[bool](readOnly)

	return t
}

// Autocomplete tells browsers and password managers what to fill in, with
// the HTML autocomplete token, such as "email", "one-time-code" or
// "new-password", or "off" to ask them not to suggest values, and takes what
// Placeholder takes. An empty text leaves it to the browser. Password
// managers may ignore "off".
func (t *TextInput) Autocomplete[V string | func(ctx *Context) (string, error) | Expression[string]](autocomplete V) *TextInput {
	t.autocomplete = NewProp[string](autocomplete)

	return t
}

// Autocapitalize sets how a phone's keyboard capitalizes what the user
// types, as [Autocapitalize] describes: an Autocapitalize, "" to leave it to
// the browser, a callback, or an [Expression] the browser follows.
func (t *TextInput) Autocapitalize[V Autocapitalize | func(ctx *Context) (Autocapitalize, error) | Expression[Autocapitalize]](autocapitalize V) *TextInput {
	t.autocapitalize = NewProp[Autocapitalize](autocapitalize)

	return t
}

// InputMode sets which keyboard a phone shows, as [InputMode] describes: an
// InputMode, "" to leave it to the input type, a callback, or an [Expression]
// the browser follows. It doesn't change what the input accepts.
func (t *TextInput) InputMode[V InputMode | func(ctx *Context) (InputMode, error) | Expression[InputMode]](inputMode V) *TextInput {
	t.inputMode = NewProp[InputMode](inputMode)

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

// DefaultState returns the value Default sets, as a number for a numeric
// or integer input.
func (t *TextInput) DefaultState(ctx *Context) (any, error) {
	value, err := t.value.resolve(ctx, ctx.State)
	if err != nil {
		return nil, err
	}

	return t.browserValue(ctx, value)
}

// BrowserState converts filled numbers and bools to text, or, for a numeric
// or integer input, filled text such as "19.99" to a number.
func (t *TextInput) BrowserState(ctx *Context, value any) (any, error) {
	return t.browserValue(ctx, value)
}

func (t *TextInput) browserValue(ctx *Context, value any) (any, error) {
	inputType, err := t.inputType.resolve(ctx, ctx.State)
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
func (t *TextInput) SubmittedState(ctx *Context, value any) (any, error) {
	inputType, err := t.inputType.resolve(ctx, ctx.State)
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
func (t *TextInput) ValidateState(ctx *Context, value any, field ResolvedField) (string, error) {
	inputType, err := t.inputType.resolve(ctx, ctx.State)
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

	maxLength, err := t.maxLength.resolve(ctx, ctx.State)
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
// length, browser input settings, datalist and whether it's revealable, which the form resolves for
// its state.
func (t *TextInput) Props(*Context, ResolvedField) (any, error) {
	return map[string]any{
		"type":         MapProp(t.inputType, func(inputType InputType) any { return inputType.known() }),
		"placeholder":  MapProp(t.placeholder, textOrNull),
		"prefix":       MapProp(t.prefix, textOrNull),
		"suffix":       MapProp(t.suffix, textOrNull),
		"maxLength":    MapProp(t.maxLength, positiveOrNull),
		"datalist":     MapProp(t.datalist, listOrEmpty),
		"revealable":   t.revealable,
		"minValue":     t.minValue,
		"maxValue":     t.maxValue,
		"step":         MapProp(t.step, func(step float64) any { return stepOrOne(step) }),
		"readOnly":     t.readOnly,
		"autocomplete": MapProp(t.autocomplete, textOrNull),
		"autocapitalize": MapProp(t.autocapitalize, knownOrNull(
			AutocapitalizeNone, AutocapitalizeSentences, AutocapitalizeWords, AutocapitalizeCharacters,
		)),
		"inputMode": MapProp(t.inputMode, knownOrNull(
			InputModeNone, InputModeText, InputModeDecimal, InputModeNumeric,
			InputModeTel, InputModeSearch, InputModeEmail, InputModeURL,
		)),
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

// validateNumber returns the validation message for the value of a numeric
// or integer input, or "".
func (t *TextInput) validateNumber(ctx *Context, value any, field ResolvedField, inputType InputType) (string, error) {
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

		if math.Abs(float) > maxSafeInteger {
			return strings.NewReplacer(":min", "-"+formatNumber(maxSafeInteger), ":max", formatNumber(maxSafeInteger)).
				Replace(field.ValidationMessage("between", "The :attribute field must be between :min and :max.")), nil
		}
	} else if significantDigits(float) > maxSignificantDigits {
		return strings.ReplaceAll(
			field.ValidationMessage("significant_digits", "The :attribute field must not have more than :max significant digits."),
			":max", strconv.Itoa(maxSignificantDigits),
		), nil
	}

	min, err := t.minValue.resolve(ctx, ctx.State)
	if err != nil {
		return "", err
	}

	if min != nil && float < *min {
		return strings.ReplaceAll(field.ValidationMessage("min_value", "The :attribute field must be at least :min."), ":min", formatNumber(*min)), nil
	}

	max, err := t.maxValue.resolve(ctx, ctx.State)
	if err != nil {
		return "", err
	}

	if max != nil && float > *max {
		return strings.ReplaceAll(field.ValidationMessage("max_value", "The :attribute field must not be greater than :max."), ":max", formatNumber(*max)), nil
	}

	step, err := t.step.resolve(ctx, ctx.State)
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

// maxSafeInteger is the largest integer the browser holds exactly, 2^53 - 1.
const maxSafeInteger = 9007199254740991.0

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

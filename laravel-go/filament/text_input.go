package filament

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

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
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
	FieldBase[*TextInput]
	Affixes[*TextInput]

	inputType      Prop[InputType]
	value          Prop[string]
	placeholder    Prop[string]
	lengths        fields.TextLengths[Context, Prop[int]]
	inputMode      Prop[string]
	autocomplete   Prop[string]
	autocapitalize Prop[string]
	readOnly       Prop[bool]
	telRegex       Prop[string]
	mask           Prop[any] // A pattern string or a *Mask.
	datalist       Prop[[]string]
	revealable     Prop[bool]
	copyable       Prop[bool]
	copyMessage    Prop[string]
	minValue       Prop[*float64]
	maxValue       Prop[*float64]
	step           Prop[float64]
}

var _ Field = (*TextInput)(nil)

// NewTextInput returns a text input for the form value name. Until
// [TextInput.Label] sets one, its label comes from the name: `site_name`
// is labelled "Site name".
func NewTextInput(name string) *TextInput {
	input := &TextInput{
		inputType: NewProp[InputType](InputTypeText),
	}
	input.FieldBase = NewFieldBase(input, "text-input", name)
	input.Affixes = NewAffixes(input)
	input.input = inputHooks{schema: input.jsonSchema, fills: input.defaultFills}

	return input
}

// Type sets what the input holds, as [InputType] describes: an
// InputType, a callback that works it out from ctx each time the form renders
// and validates, or an [Expression] the browser follows as the user changes the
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
func (t *TextInput) Type[V InputType | func(ctx *Context) (InputType, error) | Expression[InputType]](inputType V) *TextInput {
	t.inputType = NewProp[InputType](inputType)

	return t
}

// Email accepts only email addresses, as [InputTypeEmail] does.
func (t *TextInput) Email() *TextInput { return t.Type(InputTypeEmail) }

// Password hides what the user types, as [InputTypePassword] does. Its value
// still reaches the browser when the form fills or a hook sets it, so leave
// passwords out of [FormBase.FillUsing], and hash them with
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
func (t *TextInput) IsNumeric(ctx *Context) (bool, error) {
	inputType, err := t.inputType.Resolve(ctx)

	return inputType.isNumber(), err
}

// ShowsConflictValues withholds password values even for revealable inputs.
func (t *TextInput) ShowsConflictValues(ctx *Context) (bool, error) {
	inputType, err := t.inputType.Resolve(ctx)

	return inputType != InputTypePassword, err
}

// CanPreserveValue excludes passwords from the next draft.
func (t *TextInput) CanPreserveValue(ctx *Context) (bool, error) {
	inputType, err := t.inputType.Resolve(ctx)

	return inputType != InputTypePassword, err
}

// AgentDraft is internal to Filament components.
func (t *TextInput) AgentDraft(ctx *Context) (share, suggest bool, err error) {
	inputType, err := t.inputType.Resolve(ctx)
	if err != nil || inputType == InputTypePassword {
		return false, false, err
	}
	readOnly, err := t.readOnly.Resolve(ctx)

	return !readOnly, !readOnly && !inputType.isNumber(), err
}

// Revealable shows a button that reveals and hides what the user types while
// the input is an [InputTypePassword], which a disabled field disables: a
// bool, a callback, or an [Expression] the browser follows. Revealing changes only what the
// screen shows, so the value is as exposed as with [TextInput.Password]
// alone.
func (t *TextInput) Revealable[V bool | func(ctx *Context) (bool, error) | Expression[bool]](revealable V) *TextInput {
	t.revealable = NewProp[bool](revealable)

	return t
}

// Copyable enables copying the displayed input text, excluding affixes.
// Disabled inputs and concealed passwords cannot be copied; read-only inputs can.
func (t *TextInput) Copyable[V bool | func(ctx *Context) (bool, error) | Expression[bool]](copyable V) *TextInput {
	t.copyable = NewProp[bool](copyable)

	return t
}

// CopyMessage sets the visible, politely announced success message,
// [DefaultCopyMessage] by default or when it's empty: a string, a callback,
// or an [Expression].
func (t *TextInput) CopyMessage[V string | func(ctx *Context) (string, error) | Expression[string]](message V) *TextInput {
	t.copyMessage = NewProp[string](message)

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
// (nil for no minimum), or an [Expression] the browser follows.
// Steps count from it.
func (t *TextInput) MinValue[V int | float64 | func(ctx *Context) (float64, error) | func(ctx *Context) (*float64, error) | Expression[float64]](min V) *TextInput {
	t.minValue = optionalNumber(min)

	return t
}

// MaxValue sets the highest number a numeric or integer input accepts, and
// takes what MinValue takes.
func (t *TextInput) MaxValue[V int | float64 | func(ctx *Context) (float64, error) | func(ctx *Context) (*float64, error) | Expression[float64]](max V) *TextInput {
	t.maxValue = optionalNumber(max)

	return t
}

// Step sets how far a numeric or integer input steps, counted from MinValue,
// or from 0 without one: a number, a callback, or an [Expression]
// the browser follows. The value must land on a step. Without one, or with
// one that isn't positive, a numeric input takes any decimal and an integer
// input any integer.
func (t *TextInput) Step[V int | float64 | func(ctx *Context) (float64, error) | Expression[float64]](step V) *TextInput {
	switch step := any(step).(type) {
	case int:
		t.step = NewProp[float64](float64(step))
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

		return NewProp[*float64](&number)
	case float64:
		return NewProp[*float64](&value)
	case func(ctx *Context) (*float64, error):
		return NewProp[*float64](value)
	case func(ctx *Context) (float64, error):
		return NewProp[*float64](func(ctx *Context) (*float64, error) {
			number, err := value(ctx)

			return &number, err
		})
	case Expression[float64]:
		return NewProp[*float64](Expression[*float64](value))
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

// Length sets the exact number of characters the input needs, which it also
// validates, or of digits for a numeric or integer input: an int, a callback,
// or an [Expression] the browser follows. It sets MaxLength and
// MinLength too, and a length that isn't positive sets no limit.
func (t *TextInput) Length[V int | func(ctx *Context) (int, error) | Expression[int]](length V) *TextInput {
	t.lengths.Exact = NewProp[int](length)
	t.lengths.Max = t.lengths.Exact
	t.lengths.Min = t.lengths.Exact

	return t
}

// MaxLength sets the most characters the input accepts, which it also
// validates, or the most digits for a numeric or integer input: an int, a
// callback, or an [Expression] the browser follows. A length that
// isn't positive sets no limit.
func (t *TextInput) MaxLength[V int | func(ctx *Context) (int, error) | Expression[int]](length V) *TextInput {
	t.lengths.Max = NewProp[int](length)

	return t
}

// MinLength sets the fewest characters the input needs, which it also
// validates, or the fewest digits for a numeric or integer input, and takes
// what MaxLength takes.
func (t *TextInput) MinLength[V int | func(ctx *Context) (int, error) | Expression[int]](length V) *TextInput {
	t.lengths.Min = NewProp[int](length)

	return t
}

// InputMode sets the input's `inputmode` attribute, which chooses the
// keyboard on phones, such as "decimal": a string, a callback, or an
// [Expression] the browser follows. An empty text leaves the type's
// own keyboard.
func (t *TextInput) InputMode[V string | func(ctx *Context) (string, error) | Expression[string]](mode V) *TextInput {
	t.inputMode = NewProp[string](mode)

	return t
}

// Autocomplete sets the input's `autocomplete` attribute, such as "off",
// "on" or "one-time-code": a string, a callback, or an
// [Expression] the browser follows. An empty text leaves it to the
// browser.
func (t *TextInput) Autocomplete[V string | func(ctx *Context) (string, error) | Expression[string]](autocomplete V) *TextInput {
	t.autocomplete = NewProp[string](autocomplete)

	return t
}

// Autocapitalize sets the input's `autocapitalize` attribute, such as "off",
// "on" or "words", and takes what Autocomplete takes.
func (t *TextInput) Autocapitalize[V string | func(ctx *Context) (string, error) | Expression[string]](autocapitalize V) *TextInput {
	t.autocapitalize = NewProp[string](autocapitalize)

	return t
}

// ReadOnly lets the user focus and copy the value but not change it, which
// the form still submits: a bool, a callback, or an [Expression]
// the browser follows.
func (t *TextInput) ReadOnly[V bool | func(ctx *Context) (bool, error) | Expression[bool]](readOnly V) *TextInput {
	t.readOnly = NewProp[bool](readOnly)

	return t
}

// TelRegex replaces the pattern an [InputTypeTel] input's value must match,
// [DefaultTelRegex] by default or when it's empty, which the server checks:
// an RE2 pattern, such as `^[0-9]+$`, or a callback that works it out from
// ctx each time the form submits. An invalid fixed pattern fails the
// panel's startup check, and one from a callback fails the request.
func (t *TextInput) TelRegex[V string | func(ctx *Context) (string, error)](regex V) *TextInput {
	t.telRegex = NewProp[string](regex)

	return t
}

// Validate reports a fixed TelRegex that isn't a valid RE2 pattern.
func (t *TextInput) Validate() error {
	if regex, fixed := t.telRegex.Value(); fixed && regex != "" {
		if _, err := regexp.Compile(regex); err != nil {
			return fmt.Errorf("its TelRegex isn't a valid RE2 pattern: %w", err)
		}
	}

	return nil
}

// Mask formats the text as the user types: a pattern such as
// "(999) 999-9999", where `9` takes a digit, `a` a letter and `*` either and
// other characters are added as the user reaches them, a [*Mask] the frontend
// registers, a callback returning either (an empty pattern or a nil *Mask for
// none), or an [Expression] the browser follows that returns a pattern. The
// server validates what the browser submits as usual, so remove the mask's
// characters with StripCharacters. A numeric or integer input with a mask
// holds the text, which the server converts.
func (t *TextInput) Mask[V string | *Mask | func(ctx *Context) (string, error) | func(ctx *Context) (*Mask, error) | Expression[string]](mask V) *TextInput {
	switch mask := any(mask).(type) {
	case *Mask:
		if mask == nil {
			panic("filament: Mask takes a pattern or a *Mask, not a nil *Mask")
		}
		t.mask = fixed[any](mask)
	case func(*Context) (string, error):
		t.mask = maskCallback(mask)
	case func(*Context) (*Mask, error):
		t.mask = maskCallback(mask)
	case Expression[string]:
		t.mask = Prop[any]{expr: mask.node}
	default:
		t.mask = fixed[any](mask)
	}

	return t
}

func maskCallback[T string | *Mask](callback func(ctx *Context) (T, error)) Prop[any] {
	using := NewProp[T](callback).using

	return Prop[any]{using: func(ctx *Context) (any, error) { return using(ctx) }}
}

// maskOrNull returns a mask as the browser receives it, or nil for an empty
// pattern or a nil *Mask.
func maskOrNull(mask any) any {
	switch mask := mask.(type) {
	case string:
		return wire.TextOrNull(mask)
	case *Mask:
		if mask != nil {
			return mask
		}
	}

	return nil
}

// holdsText reports whether a numeric or integer input keeps its text for
// the server to convert, because it cleans up or masks it. It checks the
// settings without running callbacks, so a callback or expression that
// resolves to no mask still holds text, which the browser shows in a text box.
func (t *TextInput) holdsText() bool {
	return t.HasStateCleanup() || (t.mask.value != nil && t.mask.value != "") || t.mask.dynamic()
}

// Datalist suggests values as the user types, such as
// []string{"BMW", "Ford", "Toyota"}: a list, a callback that works it out
// from ctx each time the form renders, or an [Expression] the browser follows. The
// user can still type any other value, and the suggestions aren't
// validated; use a forms.Select to limit the value to a list.
func (t *TextInput) Datalist[V []string | func(ctx *Context) ([]string, error) | Expression[[]string]](values V) *TextInput {
	t.datalist = NewProp[[]string](values)
	if fixedValues, ok := any(values).([]string); ok {
		t.datalist = NewProp[[]string](slices.Clone(fixedValues))
	}

	return t
}

// LocalItemSupport requires a fixed conversion and default for new items.
func (t *TextInput) LocalItemSupport() LocalItemSupport {
	if HasCallbacks(t.inputType, t.placeholder, t.lengths.Exact, t.lengths.Max, t.lengths.Min, t.inputMode, t.autocomplete,
		t.autocapitalize, t.readOnly, t.telRegex, t.mask, t.datalist, t.revealable, t.copyable, t.copyMessage, t.minValue, t.maxValue, t.step) || t.HasAffixCallbacks() {
		return LocalItemSupport{}
	}
	_, fixedType := t.inputType.Value()
	_, fixedDefault := t.value.Value()

	return LocalItemSupport{Component: t, FixedDefault: fixedType && fixedDefault}
}

// DefaultState returns the value Default sets in its browser representation.
func (t *TextInput) DefaultState(ctx *Context) (any, error) {
	value, err := t.value.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return t.browserValue(ctx, value)
}

// BrowserState converts filled numbers and bools to text, or, for a numeric
// or integer input, filled text such as "19.99" to a number unless the
// field cleans up or masks it first.
func (t *TextInput) BrowserState(ctx *Context, value any) (any, error) {
	return t.browserValue(ctx, value)
}

func (t *TextInput) browserValue(ctx *Context, value any) (any, error) {
	inputType, err := t.inputType.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	if inputType.isNumber() {
		if t.holdsText() {
			return value, nil
		}

		return numberOf(value), nil
	}

	return wire.TextOf(value), nil
}

// SubmittedState submits an empty value as nil, whether or not the app
// converts empty strings itself. A numeric input
// submits its number as decimal text, such as "19.99", and an integer input
// as an int64.
func (t *TextInput) SubmittedState(ctx *Context, value any) (any, error) {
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
func (t *TextInput) ValidateState(ctx *Context, value any, field ResolvedField) (string, error) {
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
		return field.ValidationMessage("string", localization.Get(ctx, "The :attribute field must be a string.")), nil
	}

	if strings.TrimSpace(text) == "" {
		return field.RequiredError(nil), nil
	}

	if message, err := t.lengths.Validate(ctx, field.ValidationMessage, len([]rune(text)), true, false); message != "" || err != nil {
		return message, err
	}

	if phonePattern != nil && !phonePattern.MatchString(text) {
		return field.ValidationMessage("regex", localization.Get(ctx, "filament-forms::validation.tel")), nil
	}

	// Laravel's own rules, so Filament accepts the values an app's rules do.
	switch inputType {
	case InputTypeEmail:
		if rule.Email.Validate(ctx, validation.Field{Value: text}) != nil {
			return field.ValidationMessage("email", localization.Get(ctx, "The :attribute field must be a valid email address.")), nil
		}
	case InputTypeURL:
		if rule.URLSchemes("http", "https").Validate(ctx, validation.Field{Value: text}) != nil {
			return field.ValidationMessage("url", localization.Get(ctx, "The :attribute field must be a valid URL.")), nil
		}
	}

	return "", nil
}

// Props returns the input's type, placeholder, prefix, suffix, lengths,
// keyboard and autofill attributes, mask, datalist and whether it's read-only or
// revealable, which the form resolves for its state.
func (t *TextInput) Props(ctx *Context, _ ResolvedField) (any, error) {
	props := map[string]any{
		"type":           MapProp(t.inputType, func(inputType InputType) any { return inputType.known() }),
		"placeholder":    MapProp(t.placeholder, wire.TextOrNull),
		"maxLength":      MapProp(t.lengths.Max, wire.PositiveOrNull),
		"minLength":      MapProp(t.lengths.Min, wire.PositiveOrNull),
		"inputMode":      MapProp(t.inputMode, wire.TextOrNull),
		"autocomplete":   MapProp(t.autocomplete, wire.TextOrNull),
		"autocapitalize": MapProp(t.autocapitalize, wire.TextOrNull),
		"readOnly":       t.readOnly,
		"mask":           MapProp(t.mask, maskOrNull),
		"datalist":       MapProp(t.datalist, listOrEmpty),
		"revealable":     t.revealable,
		"copyable":       t.copyable,
		"copyMessage": MapProp(t.copyMessage, func(message string) any {
			return cmp.Or(message, localization.Get(ctx, "filament-forms::components.text_input.actions.copy.message"))
		}),
		"minValue": t.minValue,
		"maxValue": t.maxValue,
		"step":     MapProp(t.step, positiveStepOrNull),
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
func (t *TextInput) validateNumber(ctx *Context, value any, field ResolvedField, inputType InputType) (string, error) {
	if value == nil || value == "" && t.holdsText() {
		return field.RequiredError(nil), nil
	}

	float, ok := t.numberValue(value)
	if !ok || math.IsInf(float, 0) || math.IsNaN(float) {
		return field.ValidationMessage("numeric", localization.Get(ctx, "The :attribute field must be a number.")), nil
	}

	if inputType == InputTypeInteger {
		if float != math.Trunc(float) {
			return field.ValidationMessage("integer", localization.Get(ctx, "The :attribute field must be an integer.")), nil
		}

		if math.Abs(float) > wire.MaxSafeInteger {
			return strings.NewReplacer(":min", "-"+formatNumber(wire.MaxSafeInteger), ":max", formatNumber(wire.MaxSafeInteger)).
				Replace(field.ValidationMessage("between", localization.Get(ctx, "The :attribute field must be between :min and :max."))), nil
		}
	} else if significantDigits(float) > maxSignificantDigits {
		return strings.ReplaceAll(
			field.ValidationMessage("significant_digits", localization.Get(ctx, "filament-forms::validation.significant_digits")),
			":max", strconv.Itoa(maxSignificantDigits),
		), nil
	}

	min, err := t.minValue.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if min != nil && float < *min {
		return strings.ReplaceAll(field.ValidationMessage("min", localization.Get(ctx, "The :attribute field must be at least :min.")), ":min", formatNumber(*min)), nil
	}

	max, err := t.maxValue.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if max != nil && float > *max {
		return strings.ReplaceAll(field.ValidationMessage("max", localization.Get(ctx, "The :attribute field must not be greater than :max.")), ":max", formatNumber(*max)), nil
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
		fallback := localization.Get(ctx, "The :attribute field must be a multiple of :value.")
		if base != 0 {
			fallback = localization.Get(ctx, "filament-forms::validation.multiple_of_with_min")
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

	return t.lengths.Validate(ctx, field.ValidationMessage, len(digits), digits != "", true)
}

// jsonSchema describes a number for a numeric input and text otherwise, with
// its fixed bounds. Required text needs at least one character; empty optional
// text is submitted as null.
func (t *TextInput) jsonSchema(required bool) map[string]any {
	inputType, fixed := t.inputType.Value()
	if !fixed {
		return map[string]any{}
	}

	if inputType.isNumber() {
		schema := map[string]any{"type": "number"}
		if inputType == InputTypeInteger {
			schema["type"] = "integer"
		}
		for name, setting := range map[string]Prop[*float64]{"minimum": t.minValue, "maximum": t.maxValue} {
			if bound, fixed := setting.Value(); fixed && bound != nil {
				schema[name] = *bound
			}
		}

		return schema
	}

	schema := t.lengths.JSONSchema(required)
	switch inputType {
	case InputTypeEmail:
		schema["format"] = "email"
	case InputTypeURL:
		schema["format"] = "uri"
	}

	return schema
}

// defaultFills reports whether the default fills a missing value: text that
// isn't empty, or a callback or expression.
func (t *TextInput) defaultFills() bool {
	value, fixed := t.value.Value()

	return !fixed || value != ""
}

func (t *TextInput) telPattern(ctx *Context, field ResolvedField) (*regexp.Regexp, error) {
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
		if !t.holdsText() || !isDecimal(text) {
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

package forms

import (
	"encoding/json"
	"reflect"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
)

// Checkbox is a checkbox for a true or false value, such as agreeing to
// terms.
type Checkbox struct {
	filament.FieldBase[*Checkbox]

	stateName string
	value     filament.Prop[bool]
	inline    filament.Prop[bool]
	accepted  filament.Prop[bool]
	declined  filament.Prop[bool]
}

var _ filament.Field = (*Checkbox)(nil)

// NewCheckbox returns a checkbox for the form value name, unchecked until the
// form fills it. Until [Checkbox.Label] sets one, its label comes from the
// name: `accepts_terms` is labelled "Accepts terms".
func NewCheckbox(name string) *Checkbox {
	checkbox := &Checkbox{
		stateName: name,
		inline:    filament.NewProp[bool](true),
	}
	checkbox.FieldBase = filament.NewFieldBase(checkbox, "checkbox", name)

	return checkbox
}

// Default sets whether the box starts checked when the form has no value: a
// bool, a callback that works it out from ctx, or an [filament.Expression]
// the server works out.
func (c *Checkbox) Default[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](value V) *Checkbox {
	c.value = filament.NewProp[bool](value)

	return c
}

// Inline sets whether the label sits beside the box, true until it's set, or
// above it: a bool, a callback that works it out from ctx, or an
// [filament.Expression] the browser follows. [filament.FieldBase.InlineLabel]
// takes precedence.
func (c *Checkbox) Inline[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](inline V) *Checkbox {
	c.inline = filament.NewProp[bool](inline)

	return c
}

// Accepted sets whether the box must be checked, such as to accept terms,
// with Laravel's accepted rule and message: a bool, a callback that works it
// out from ctx when the form validates, or an [filament.Expression].
func (c *Checkbox) Accepted[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](accepted V) *Checkbox {
	c.accepted = filament.NewProp[bool](accepted)

	return c
}

// Declined sets whether the box must be unchecked, with Laravel's declined
// rule and message, as [Checkbox.Accepted] takes it.
func (c *Checkbox) Declined[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](declined V) *Checkbox {
	c.declined = filament.NewProp[bool](declined)

	return c
}

// FixIndistinctState sets whether checking the box in a repeater item
// unchecks it in the repeater's other items: a bool, or a callback that works
// it out from ctx. While it holds, it also makes the checkbox
// [filament.FieldBase.Distinct] and [filament.FieldBase.Live].
func (c *Checkbox) FixIndistinctState[V bool | func(ctx *filament.Context) (bool, error)](condition V) *Checkbox {
	fix := filament.NewProp[bool](condition)
	fields.DistinctWhen(c, fix)

	return c.Live(condition).AfterStateUpdated(func(ctx *filament.Context) error {
		return uncheckSiblingItems(ctx, c, c.stateName, fix)
	})
}

// LocalItemSupport lets new repeater items render the checkbox in the browser
// while its label position needs no callback.
func (c *Checkbox) LocalItemSupport() filament.LocalItemSupport {
	if filament.HasCallbacks(c.inline) {
		return filament.LocalItemSupport{}
	}
	_, fixedDefault := c.value.Value()

	return filament.LocalItemSupport{Component: c, FixedDefault: fixedDefault}
}

// DefaultState returns whether Default checks the box.
func (c *Checkbox) DefaultState(ctx *filament.Context) (any, error) {
	return c.value.Resolve(ctx)
}

// BrowserState checks the box for a loaded value unless it's blank, false, 0
// or "0", as PHP's boolval reads it.
func (c *Checkbox) BrowserState(_ *filament.Context, value any) (any, error) {
	return loadedBoolean(value), nil
}

// SubmittedState converts a value that Laravel's boolean rule accepts, or a
// blank one, to true or false, and leaves anything else to fail validation.
func (c *Checkbox) SubmittedState(_ *filament.Context, value any) (any, error) {
	return submittedBoolean(value), nil
}

// ValidateState requires true or false, which [Checkbox.Accepted] and
// [Checkbox.Declined] may narrow.
func (c *Checkbox) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	return booleanError(ctx, value, field, c.accepted, c.declined)
}

// Props returns where the label sits.
func (c *Checkbox) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{"inline": c.inline}, nil
}

// loadedBoolean reports whether a loaded value checks the box.
func loadedBoolean(value any) bool {
	switch value := value.(type) {
	case nil:
		return false
	case bool:
		return value
	case string:
		return strings.TrimSpace(value) != "" && value != "0"
	case json.Number:
		number, err := value.Float64()
		return err != nil || number != 0
	case []any:
		return len(value) > 0
	case map[string]any:
		return len(value) > 0
	}

	number := reflect.ValueOf(value)
	switch {
	case number.CanInt():
		return number.Int() != 0
	case number.CanUint():
		return number.Uint() != 0
	case number.CanFloat():
		return number.Float() != 0
	}

	return true
}

// submittedBoolean returns a value Laravel's boolean rule accepts, or a blank
// one, as true or false, and anything else unchanged, so it fails validation.
func submittedBoolean(value any) any {
	switch value {
	case nil, false, "", "0", 0, int64(0), float64(0), json.Number("0"):
		return false
	case true, "1", 1, int64(1), float64(1), json.Number("1"):
		return true
	default:
		return value
	}
}

// uncheckSiblingItems unchecks field's value name in its repeater's other
// items once it's checked and fix holds.
func uncheckSiblingItems(ctx *filament.Context, field any, name string, fix filament.Prop[bool]) error {
	if ctx.Get(name) != true {
		return nil
	}
	if applies, err := fix.Resolve(ctx); err != nil || !applies {
		return err
	}

	for path, sibling := range fields.SiblingRepeaterItemStates(ctx, field) {
		if sibling == true {
			ctx.Set("/"+path, false)
		}
	}

	return nil
}

// booleanError returns the message for a value that isn't true or false, or
// that accepted or declined rejects, or "".
func booleanError(ctx *filament.Context, value any, field filament.ResolvedField, accepted, declined filament.Prop[bool]) (string, error) {
	checked, ok := value.(bool)
	if !ok {
		return field.ValidationMessage("boolean", "The :attribute field must be true or false."), nil
	}

	if mustAccept, err := accepted.Resolve(ctx); err != nil || (mustAccept && !checked) {
		return field.ValidationMessage("accepted", "The :attribute field must be accepted."), err
	}

	if mustDecline, err := declined.Resolve(ctx); err != nil || (mustDecline && checked) {
		return field.ValidationMessage("declined", "The :attribute field must be declined."), err
	}

	return "", nil
}

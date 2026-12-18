package filament

import (
	"context"
	"encoding/json"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

// Checkbox holds a boolean value, such as whether the user agrees to the terms.
type Checkbox struct {
	FieldBase[*Checkbox]

	value              Prop[bool]
	inline             Prop[bool]
	acceptedRule       int
	declinedRule       int
	fixIndistinctState *Prop[bool]
}

var _ Field = (*Checkbox)(nil)

// NewCheckbox returns a checkbox for the form value name, unchecked until the
// form fills it. Until [Checkbox.Label] sets one, its label comes from the
// name: `accepts_terms` is labelled "Accepts terms".
func NewCheckbox(name string) *Checkbox {
	checkbox := &Checkbox{inline: fixed(true)}
	checkbox.FieldBase = NewFieldBase(checkbox, "checkbox", name)
	checkbox.typeRule = booleanTypeRule

	return checkbox
}

// Default sets whether the box starts checked when the form has no value: a
// bool, a callback that works it out from ctx, or an [Expression]
// the server works out.
func (c *Checkbox) Default[V flagSetting](value V) *Checkbox {
	c.value = NewProp[bool](value)

	return c
}

// Inline sets whether the label sits beside the box, true until it's set, or
// above it: a bool, a callback that works it out from ctx, or an
// [Expression] the browser follows. [FieldBase.InlineLabel]
// takes precedence.
func (c *Checkbox) Inline[V flagSetting](inline V) *Checkbox {
	c.inline = NewProp[bool](inline)

	return c
}

// Accepted sets whether the box must be checked, such as to accept terms,
// with Laravel's accepted rule and message: a bool, a callback that works it
// out from ctx when the form validates, or an [Expression].
func (c *Checkbox) Accepted[V flagSetting](accepted V) *Checkbox {
	c.setRuleWhen(&c.acceptedRule, rule.Accepted, NewProp[bool](accepted))

	return c
}

// Declined sets whether the box must be unchecked, with Laravel's declined
// rule and message, as [Checkbox.Accepted] takes it.
func (c *Checkbox) Declined[V flagSetting](declined V) *Checkbox {
	c.setRuleWhen(&c.declinedRule, rule.Declined, NewProp[bool](declined))

	return c
}

// FixIndistinctState sets whether checking the box in a repeater item
// unchecks it in the repeater's other items: a bool, or a callback that works
// it out from ctx. While it holds, it also makes the checkbox
// [FieldBase.Distinct] and [FieldBase.Live].
func (c *Checkbox) FixIndistinctState[V bool | func(ctx *Context) (bool, error)](condition V) *Checkbox {
	setFixIndistinctState(&c.FieldBase, &c.fixIndistinctState, NewProp[bool](condition))

	return c.Live(condition)
}

// LocalItemSupport lets new repeater items render the checkbox in the browser
// while its label position needs no callback.
func (c *Checkbox) LocalItemSupport() LocalItemSupport {
	if HasCallbacks(c.inline) {
		return LocalItemSupport{}
	}
	_, fixedDefault := c.value.Value()

	return LocalItemSupport{Component: c, FixedDefault: fixedDefault}
}

// DefaultState returns whether Default checks the box.
func (c *Checkbox) DefaultState(ctx *Context) (any, error) {
	return c.value.Resolve(ctx)
}

// BrowserState checks the box for a loaded value unless it's blank, false, 0
// or "0", as PHP's boolval reads it.
func (c *Checkbox) BrowserState(_ *Context, value any) (any, error) {
	return loadedBoolean(value), nil
}

// SubmittedState converts a value that Laravel's boolean rule accepts, or a
// blank one, to true or false, and leaves anything else to fail validation.
func (c *Checkbox) SubmittedState(_ *Context, value any) (any, error) {
	return submittedBoolean(value), nil
}

// Props returns where the label sits.
func (c *Checkbox) Props(_ *Context, field ResolvedField) (any, error) {
	if field.fixedInlineLabel {
		return map[string]any{"inline": false}, nil
	}

	return map[string]any{"inline": c.inline}, nil
}

// setRuleWhen sets the rule at index to fieldRule while condition holds.
func (f *fieldSettings) setRuleWhen(index *int, fieldRule validation.Rule, condition Prop[bool]) {
	f.setRules(index, func(ctx *Context) ([]validation.Rule, error) {
		if applies, err := condition.Resolve(ctx); err != nil || !applies {
			return nil, err
		}

		return []validation.Rule{fieldRule}, nil
	})
}

// booleanTypeRule accepts only the bool SubmittedState converts valid input
// to. Unlike rule.Boolean, it rejects the strings "true" and "false".
var booleanTypeRule = rule.Func(func(_ context.Context, field validation.Field) error {
	if _, ok := field.Value.(bool); !ok {
		return &validation.Failure{Rule: "boolean"}
	}

	return nil
})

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
	if text, ok := value.(string); ok && strings.TrimSpace(text) == "" {
		return false
	}

	switch value {
	case nil, false, "0", 0, int64(0), float64(0), json.Number("0"):
		return false
	case true, "1", 1, int64(1), float64(1), json.Number("1"):
		return true
	default:
		return value
	}
}

// setFixIndistinctState makes the field distinct and unchecks it in its
// repeater's other items while condition holds, the latest call's condition.
func setFixIndistinctState[Self any](field *FieldBase[Self], fix **Prop[bool], condition Prop[bool]) {
	if *fix == nil {
		field.distinctWhen(NewProp[bool](func(ctx *Context) (bool, error) {
			return (*fix).Resolve(ctx)
		}))
		field.AfterStateUpdated(func(ctx *Context) error {
			return uncheckSiblingItems(ctx, field, **fix)
		})
	}
	*fix = &condition
}

// uncheckSiblingItems unchecks the field in the repeater's other items.
func uncheckSiblingItems[Self any](ctx *Context, field *FieldBase[Self], fix Prop[bool]) error {
	if ctx.Get(field.name) != true {
		return nil
	}
	if applies, err := fix.Resolve(ctx); err != nil || !applies {
		return err
	}

	for path, sibling := range field.siblingRepeaterItemStates(ctx, ctx.State) {
		// The last selection wins when several clicks arrive together.
		if sibling == true && !slices.Contains(ctx.laterUpdates, path) {
			ctx.Set("/"+path, false)
		}
	}

	return nil
}

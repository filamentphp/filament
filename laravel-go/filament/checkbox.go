package filament

import "go.laravel.com/validation/rule"

// Checkbox holds a boolean value.
type Checkbox struct {
	FieldBase[*Checkbox]
	value Prop[bool]
}

var _ Field = (*Checkbox)(nil)

// NewCheckbox returns an unchecked field for the form value name.
func NewCheckbox(name string) *Checkbox {
	checkbox := &Checkbox{}
	checkbox.FieldBase = NewFieldBase(checkbox, "checkbox", name)

	return checkbox.Rule(rule.Boolean)
}

// Default sets whether the checkbox starts checked when the form fills no value.
func (c *Checkbox) Default[V flagSetting](value V) *Checkbox {
	c.value = NewProp[bool](value)

	return c
}

// LocalItemSupport lets new repeater items use a fixed check state.
func (c *Checkbox) LocalItemSupport() LocalItemSupport {
	_, fixedDefault := c.value.Value()

	return LocalItemSupport{Component: c, FixedDefault: fixedDefault}
}

// DefaultState resolves the initial check state.
func (c *Checkbox) DefaultState(ctx *Context) (any, error) { return c.value.Resolve(ctx) }

// Props uses only the shared field props.
func (c *Checkbox) Props(*Context, ResolvedField) (any, error) { return nil, nil }

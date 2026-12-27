package filament

import (
	"context"
	"reflect"
	"slices"
	"strings"
)

// Constraint offers a set of operators for one readable attribute.
type Constraint struct {
	name, group     string
	attributeCase   HasAttribute
	label           Prop[string]
	attribute, icon func(context.Context) (string, error)
	attributeLabel  func(context.Context, Rule) (string, error)
	nullable        func(context.Context) (bool, error)
	operators       []*Operator
}

// NewConstraint starts a constraint with no operators.
func NewConstraint(name string) *Constraint {
	if strings.TrimSpace(name) == "" {
		panic("filament: a constraint needs a name")
	}

	return (&Constraint{name: name}).Attribute(name).Label(defaultLabel(name)).Nullable(false)
}

// NewTextConstraint offers contains, starts with, ends with and equals.
func NewTextConstraint(name string) *Constraint {
	constraint := NewConstraint(name).Icon("query-builder::constraints.text")

	return constraint.Operators(NewContainsOperator(), NewStartsWithOperator(), NewEndsWithOperator(), NewEqualsOperator(),
		NewIsFilledOperator().Visible(func(ctx context.Context) (bool, error) { return constraint.nullable(ctx) }))
}

// Name is the identifier a rule submits.
func (c *Constraint) Name() string { return c.name }

// AttributeCase returns the original case, even after remapping the column.
func (c *Constraint) AttributeCase() HasAttribute { return c.attributeCase }

// Group places this constraint under a heading in the picker.
func (c *Constraint) Group(group string) *Constraint {
	c.group = group
	return c
}

// Label changes the name in the picker and the default summary.
func (c *Constraint) Label[V string | func(*Context) (string, error) | Expression[string]](label V) *Constraint {
	c.label = NewProp[string](label)
	return c
}

// Attribute changes the target without changing the name callers use.
func (c *Constraint) Attribute[V string | func(context.Context) (string, error)](name V) *Constraint {
	c.attribute = resourceSetting[string](name)
	return c
}

// WithoutAttribute restores the constraint name as the target.
func (c *Constraint) WithoutAttribute() *Constraint { return c.Attribute(c.name) }

// AttributeLabel replaces the constraint label in rule summaries.
func (c *Constraint) AttributeLabel[V string | func(context.Context) (string, error) | func(context.Context, Rule) (string, error)](label V) *Constraint {
	c.attributeLabel = operatorSetting[string](label)
	return c
}

// WithoutAttributeLabel restores the constraint label in summaries.
func (c *Constraint) WithoutAttributeLabel() *Constraint {
	c.attributeLabel = nil
	return c
}

// Icon changes the icon in the picker and operator field.
func (c *Constraint) Icon[V string | func(context.Context) (string, error)](icon V) *Constraint {
	c.icon = resourceSetting[string](icon)
	return c
}

// WithoutIcon removes the constraint's icon.
func (c *Constraint) WithoutIcon() *Constraint {
	c.icon = nil
	return c
}

// Nullable makes the default filled and blank comparisons available.
func (c *Constraint) Nullable[V bool | func(context.Context) (bool, error)](condition V) *Constraint {
	c.nullable = resourceSetting[bool](condition)
	return c
}

// Operators replaces all the operators, including any nullable comparisons.
func (c *Constraint) Operators(operators ...*Operator) *Constraint {
	c.operators = nil
	return c.PushOperators(operators...)
}

// PushOperators appends new names and replaces existing ones in place.
func (c *Constraint) PushOperators(operators ...*Operator) *Constraint {
	for _, operator := range operators {
		index := slices.IndexFunc(c.operators, func(other *Operator) bool { return other.name == operator.name })
		if index < 0 {
			c.operators = append(c.operators, operator)
		} else {
			c.operators[index] = operator
		}
	}

	return c
}

// UnshiftOperators moves each operator to the front, in turn.
func (c *Constraint) UnshiftOperators(operators ...*Operator) *Constraint {
	for _, operator := range operators {
		c.operators = slices.DeleteFunc(c.operators, func(other *Operator) bool { return other.name == operator.name })
		c.operators = slices.Insert(c.operators, 0, operator)
	}

	return c
}

func (c *Constraint) fromAttribute(attributeCase HasAttribute, attribute *Attribute) {
	c.attributeCase = attributeCase
	if attribute.label != nil {
		c.label = *attribute.label
	}
}

func (f resourceField) textConstraint() *Constraint {
	column := f.columnType
	for column != nil && column.Kind() == reflect.Pointer {
		column = column.Elem()
	}
	if column == nil || column.Kind() != reflect.String || f.related != nil || f.attribute.options != nil ||
		column.Implements(reflect.TypeFor[interface{ Options() []SelectOption }]()) {
		return nil
	}

	constraint := NewTextConstraint(f.attribute.name).Nullable(true)
	if attributeCase := f.attribute.attributeCase; attributeCase != nil {
		attribute := attributeCase.Attribute()
		if attribute.options != nil {
			return nil
		}
		constraint.fromAttribute(attributeCase, attribute)
	}

	return constraint
}

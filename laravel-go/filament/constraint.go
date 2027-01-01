package filament

import (
	"context"
	"reflect"
	"slices"
	"strings"
	"time"

	"go.laravel.com/date"
	"go.laravel.com/numeric"
)

// Constraint offers a set of operators for one readable attribute.
type Constraint struct {
	name, group     string
	attributeCase   HasAttribute
	label           Prop[string]
	attribute, icon func(context.Context) (string, error)
	attributeLabel  func(context.Context, Rule) (string, error)
	nullable        func(context.Context) (bool, error)
	hasTime         func(context.Context) (bool, error)
	timezone        func(context.Context) (string, error)
	isInteger       func(context.Context) (bool, error)
	operators       []*Operator
	// number lets the constraint target a related value or aggregate, which
	// only a request-local copy holds in related.
	number  bool
	related *relatedValue
}

// NewConstraint starts a constraint with no operators.
func NewConstraint(name string) *Constraint {
	if strings.TrimSpace(name) == "" {
		panic("filament: a constraint needs a name")
	}

	return (&Constraint{name: name}).Attribute(name).Label(defaultLabel(name)).Nullable(false).Time(false).Timezone("UTC").Integer(false)
}

// NewTextConstraint offers contains, starts with, ends with and equals.
func NewTextConstraint(name string) *Constraint {
	constraint := NewConstraint(name).Icon("query-builder::constraints.text")

	return constraint.Operators(NewContainsOperator(), NewStartsWithOperator(), NewEndsWithOperator(), NewEqualsOperator(),
		NewIsFilledOperator().Visible(func(ctx context.Context) (bool, error) { return constraint.nullable(ctx) }))
}

// NewDateConstraint offers is after, is before, is date, is month and is year.
func NewDateConstraint(name string) *Constraint {
	constraint := NewConstraint(name).Icon("query-builder::constraints.date")

	return constraint.Operators(NewIsAfterOperator(), NewIsBeforeOperator(), NewIsDateOperator(), NewIsMonthOperator(), NewIsYearOperator(),
		NewIsFilledOperator().CastToString(true).Visible(func(ctx context.Context) (bool, error) { return constraint.nullable(ctx) }))
}

// NewBooleanConstraint offers is true and is false.
func NewBooleanConstraint(name string) *Constraint {
	constraint := NewConstraint(name).Icon("query-builder::constraints.boolean")

	return constraint.Operators(NewIsTrueOperator(),
		NewIsFilledOperator().CastToString(true).Visible(func(ctx context.Context) (bool, error) { return constraint.nullable(ctx) }))
}

// NewNumberConstraint offers is minimum, is maximum, is between and equals. It
// may also target a related value or aggregate column the table reads.
func NewNumberConstraint(name string) *Constraint {
	constraint := NewConstraint(name).Icon("query-builder::constraints.number")
	constraint.number = true

	return constraint.Operators(NewIsMinOperator(), NewIsMaxOperator(), NewIsBetweenOperator(), NewNumberEqualsOperator(),
		NewIsFilledOperator().CastToString(true).Visible(func(ctx context.Context) (bool, error) { return constraint.nullable(ctx) }))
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

// Time makes the date operators compare dates and times, offering a time
// picker and rolling windows such as the past hour. Other operators ignore it.
func (c *Constraint) Time[V bool | func(context.Context) (bool, error)](condition V) *Constraint {
	c.hasTime = resourceSetting[bool](condition)
	return c
}

// Timezone sets where the date operators pick times, count rolling windows
// from and start each day, instead of UTC. Stored times are UTC. Other
// operators ignore it.
func (c *Constraint) Timezone[V string | func(context.Context) (string, error)](name V) *Constraint {
	c.timezone = resourceSetting[string](name)
	return c
}

// Integer makes the number operators accept only whole numbers. Other
// operators ignore it.
func (c *Constraint) Integer[V bool | func(context.Context) (bool, error)](condition V) *Constraint {
	c.isInteger = resourceSetting[bool](condition)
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

// canAggregate reports whether rules can aggregate several related values,
// instead of matching any of them.
func (c *Constraint) canAggregate() bool {
	return c.related != nil && c.related.operation == "" && c.related.field.related.many
}

// inferredConstraint offers text comparisons for strings without options,
// number comparisons for integers, floats and decimals, date comparisons for
// calendar dates and times, and true and false comparisons for bools.
func (f resourceField) inferredConstraint() *Constraint {
	column := f.columnType
	for column != nil && column.Kind() == reflect.Pointer {
		column = column.Elem()
	}
	if column == nil || f.key || f.related != nil || f.attribute.options != nil || column.Implements(reflect.TypeFor[interface{ Options() []SelectOption }]()) {
		return nil
	}
	var constraint *Constraint
	switch column.Kind() {
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64, reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64:
		constraint = NewNumberConstraint(f.attribute.name).Integer(true)
	case reflect.Float32, reflect.Float64:
		constraint = NewNumberConstraint(f.attribute.name)
	case reflect.String:
		constraint = NewTextConstraint(f.attribute.name)
	case reflect.Bool:
		constraint = NewBooleanConstraint(f.attribute.name)
	default:
		switch column {
		case reflect.TypeFor[numeric.Decimal]():
			constraint = NewNumberConstraint(f.attribute.name)
		case reflect.TypeFor[date.Date]():
			constraint = NewDateConstraint(f.attribute.name)
		case reflect.TypeFor[time.Time]():
			constraint = NewDateConstraint(f.attribute.name).Time(true)
		default:
			return nil
		}
	}
	constraint.Nullable(true)
	if attributeCase := f.attribute.attributeCase; attributeCase != nil {
		attribute := attributeCase.Attribute()
		if attribute.options != nil {
			return nil
		}
		constraint.fromAttribute(attributeCase, attribute)
	}

	return constraint
}

// inferredConstraint offers number comparisons for a count or other
// aggregate, which is always a number. A related value's type belongs to
// another model.
func (v *relatedValue) inferredConstraint() *Constraint {
	switch v.operation {
	case "count", "sum", "avg", "min", "max":
	default:
		return nil
	}
	constraint := NewNumberConstraint(v.name).Integer(v.operation == "count")
	if attributeCase := v.field.attribute.attributeCase; attributeCase != nil {
		constraint.fromAttribute(attributeCase, attributeCase.Attribute())
	}

	return constraint
}

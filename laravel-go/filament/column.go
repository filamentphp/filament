package filament

import (
	"context"
	"errors"
	"maps"
	"reflect"
	"strings"

	"go.laravel.com/str"
)

// Column displays a scalar cell. Embed [ColumnBase] and optionally override
// Props to send additional settings to a custom renderer.
type Column interface {
	columnBase() *columnSettings
	Props(ctx *Context, state any) (map[string]any, error)
}

type columnSettings struct {
	*Attribute
	kind      string
	label     Prop[string]
	state     func(*Context, Record) (any, error)
	format    func(*Context, any) (any, error)
	requires  Prop[[]string]
	aggregate *columnAggregate

	attributeCase HasAttribute
}

type columnAggregate struct {
	operation            string
	relationship, column Prop[string]
}

type aggregateName interface {
	string | func(*Context) (string, error)
}

// ColumnBase binds a column to its named attribute unless State is set.
type ColumnBase[Self any] struct {
	settings columnSettings
	self     Self
}

// NewColumnBase uses kind as the registered cell type and derives a label from name.
func NewColumnBase[Self any](self Self, kind, name string) ColumnBase[Self] {
	label := defaultLabel(str.BeforeLast(name, "."))
	if strings.TrimSpace(kind) == "" || strings.TrimSpace(label) == "" {
		panic("filament: a table column needs a type and name")
	}

	return ColumnBase[Self]{self: self, settings: columnSettings{kind: kind, Attribute: NewAttribute(name), label: fixed(label)}}
}

// Label changes the column heading. The server works out an [Expression].
func (c *ColumnBase[Self]) Label[V string | func(*Context) (string, error) | Expression[string]](label V) Self {
	c.settings.label = NewProp[string](label)

	return c.self
}

// AttributeCase returns the case the column was built from, such as by
// tables.NewTextColumnFromAttribute, or nil for a column made with a name.
func (c *ColumnBase[Self]) AttributeCase() HasAttribute { return c.settings.attributeCase }

// Sortable allows sorting by this binding, subject to the list's restrictions.
func (c *ColumnBase[Self]) Sortable[V bool | func(context.Context) (bool, error)](condition V) Self {
	c.settings.Sortable(condition)

	return c.self
}

// State replaces the binding with a fixed value or a callback on the projected record.
func (c *ColumnBase[Self]) State(state any) Self {
	c.settings.aggregate = nil
	if callback, ok := state.(func(*Context, Record) (any, error)); ok {
		if callback == nil {
			panic("filament: expected a column state callback, not nil")
		}
		c.settings.state = callback
	} else {
		if _, ok := columnWireState(c.self, state); !ok {
			panic("filament: column state must be scalar, nil or a record callback")
		}
		c.settings.state = func(*Context, Record) (any, error) { return state, nil }
	}

	return c.self
}

// Requires adds readable inputs to this column's record only.
func (c *ColumnBase[Self]) Requires[V requiredInput](attributes ...V) Self {
	c.settings.requires = requiredAttributes(attributes)

	return c.self
}

// WithoutRequires removes this column's additional inputs.
func (c *ColumnBase[Self]) WithoutRequires() Self {
	c.settings.requires = Prop[[]string]{}

	return c.self
}

// WithoutAggregate removes the summary and restores the named binding.
func (c *ColumnBase[Self]) WithoutAggregate() Self {
	c.settings.aggregate = nil

	return c.self
}

// Counts displays the number of related records.
func (c *ColumnBase[Self]) Counts[R aggregateName](relationship R) Self {
	return c.aggregate("count", relationship, "")
}

// Exists displays whether any related record exists.
func (c *ColumnBase[Self]) Exists[R aggregateName](relationship R) Self {
	return c.aggregate("exists", relationship, "")
}

// Sum displays the sum of a related column.
func (c *ColumnBase[Self]) Sum[R, C aggregateName](relationship R, column C) Self {
	return c.aggregate("sum", relationship, column)
}

// Avg displays the average of a related column.
func (c *ColumnBase[Self]) Avg[R, C aggregateName](relationship R, column C) Self {
	return c.aggregate("avg", relationship, column)
}

// Min displays the minimum of a related column.
func (c *ColumnBase[Self]) Min[R, C aggregateName](relationship R, column C) Self {
	return c.aggregate("min", relationship, column)
}

// Max displays the maximum of a related column.
func (c *ColumnBase[Self]) Max[R, C aggregateName](relationship R, column C) Self {
	return c.aggregate("max", relationship, column)
}

func (c *ColumnBase[Self]) aggregate[R, C aggregateName](operation string, relationship R, column C) Self {
	c.settings.state = nil
	c.settings.aggregate = &columnAggregate{operation, NewProp[string](relationship), NewProp[string](column)}

	return c.self
}

func (c *columnSettings) bound() bool {
	return c.state == nil && c.aggregate == nil && !strings.Contains(c.name, ".")
}

// FormatStateUsing changes only the displayed value, not its source or ordering.
func (c *ColumnBase[Self]) FormatStateUsing(format func(ctx *Context, state any) (any, error)) Self {
	if format == nil {
		panic("filament: FormatStateUsing takes a callback, not nil")
	}
	c.settings.format = format

	return c.self
}

// Props receives the formatted Go value. The table sends state separately.
func (c *ColumnBase[Self]) Props(*Context, any) (map[string]any, error) { return nil, nil }

func (c *ColumnBase[Self]) columnBase() *columnSettings { return &c.settings }

// fromAttribute copies the label and sortability as Label and Sortable would,
// and gives the resource attribute the column binds the case's decisions.
func (c *ColumnBase[Self]) fromAttribute(attributeCase HasAttribute, attribute *Attribute) {
	c.settings.attributeCase = attributeCase
	c.settings.Attribute.attributeCase = attributeCase
	if attribute.label != nil {
		c.settings.label = *attribute.label
	}
	if attribute.sortable != nil {
		c.settings.sortable = attribute.sortable
	}
}

func (c *columnSettings) cell(ctx *Context, column Column, record Record) (wireNode, error) {
	state := record.Attributes[c.name]
	var err error
	if c.state != nil {
		record.Attributes = cloneValue(record.Attributes).(map[string]any)
		state, err = c.state(ctx.Clone(), record)
		if err != nil {
			return wireNode{}, err
		}
	}
	if c.format != nil {
		state, err = c.format(ctx.Clone(), cloneValue(state))
		if err != nil {
			return wireNode{}, err
		}
	}
	if pointer := reflect.ValueOf(state); pointer.Kind() == reflect.Pointer {
		state = nil
		if !pointer.IsNil() {
			state = pointer.Elem().Interface()
		}
	}
	wireState, ok := columnWireState(column, state)
	if !ok {
		return wireNode{}, errors.New("filament: table cells must display a scalar or nil")
	}
	extra, err := column.Props(ctx.Clone(), state)
	if err != nil {
		return wireNode{}, err
	}
	props := make(map[string]any, len(extra)+1)
	maps.Copy(props, extra)
	props["state"] = wireState

	return wireNode{Type: c.kind, Props: props}, nil
}

func columnWireState(column, state any) (any, bool) {
	if normalizer, ok := column.(interface{ NormalizeColumnState(any) any }); ok {
		state = normalizer.NormalizeColumnState(state)
	}

	return entryWireState(state)
}

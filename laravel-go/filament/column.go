package filament

import (
	"context"
	"errors"
	"maps"
	"reflect"
	"strings"
)

// Column displays a scalar cell. Embed [ColumnBase] and optionally override
// Props to send additional settings to a custom renderer.
type Column interface {
	columnBase() *columnSettings
	Props(ctx *Context, state any) (map[string]any, error)
}

type columnSettings struct {
	*Attribute
	kind   string
	label  Prop[string]
	state  func(*Context, Record) (any, error)
	format func(*Context, any) (any, error)
}

// ColumnBase binds a column to its named attribute unless State is set.
type ColumnBase[Self any] struct {
	settings columnSettings
	self     Self
}

// NewColumnBase uses kind as the registered cell type and derives a label from name.
func NewColumnBase[Self any](self Self, kind, name string) ColumnBase[Self] {
	label := defaultLabel(name)
	if strings.TrimSpace(kind) == "" || strings.TrimSpace(label) == "" {
		panic("filament: a table column needs a type and name")
	}

	return ColumnBase[Self]{self: self, settings: columnSettings{kind: kind, Attribute: NewAttribute(name), label: fixed(label)}}
}

// Label changes the column heading.
func (c *ColumnBase[Self]) Label[V string | func(*Context) (string, error)](label V) Self {
	c.settings.label = OrIfBlank(NewProp[string](label), defaultLabel(c.settings.name))

	return c.self
}

// Sortable allows sorting by this binding, subject to the list's restrictions.
func (c *ColumnBase[Self]) Sortable[V bool | func(context.Context) (bool, error)](condition V) Self {
	c.settings.Sortable(condition)

	return c.self
}

// State replaces the binding with a scalar or a callback on the projected record.
func (c *ColumnBase[Self]) State(state any) Self {
	if callback, ok := state.(func(*Context, Record) (any, error)); ok {
		if callback == nil {
			panic("filament: expected a column state callback, not nil")
		}
		c.settings.state = callback
	} else {
		if _, ok := entryWireState(state); !ok {
			panic("filament: column state must be scalar, nil or a record callback")
		}
		c.settings.state = func(*Context, Record) (any, error) { return state, nil }
	}

	return c.self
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
	wireState, ok := entryWireState(state)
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

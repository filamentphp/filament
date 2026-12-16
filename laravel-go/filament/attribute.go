package filament

import (
	"context"
	"slices"
)

// ResourceAttribute is an [Attribute] or [AttributeGroup] on a resource.
type ResourceAttribute interface {
	Name() string
	members(context.Context) ([]*Attribute, bool, error)
}

// Attribute makes a model column available to a resource.
type Attribute struct {
	name     string
	readable func(context.Context) (bool, error)
	sortable func(context.Context) (bool, error)
}

// NewAttribute returns a readable column that callers can't sort by yet.
func NewAttribute(name string) *Attribute {
	return &Attribute{name: name}
}

// Name returns the model column name.
func (a *Attribute) Name() string { return a.name }

// Readable controls whether this caller may read, filter or sort by the column.
func (a *Attribute) Readable[V bool | func(context.Context) (bool, error)](condition V) *Attribute {
	a.readable = resourceCondition(condition)

	return a
}

// Sortable allows callers to request this column as a sort.
func (a *Attribute) Sortable[V bool | func(context.Context) (bool, error)](condition V) *Attribute {
	a.sortable = resourceCondition(condition)

	return a
}

func (a *Attribute) members(context.Context) ([]*Attribute, bool, error) {
	return []*Attribute{a}, true, nil
}

// AttributeGroup adds a shared readability check without nesting the values.
type AttributeGroup struct {
	name       string
	readable   func(context.Context) (bool, error)
	attributes []*Attribute
}

// NewAttributeGroup returns an empty group.
func NewAttributeGroup(name string) *AttributeGroup {
	return &AttributeGroup{name: name}
}

// Name returns the group's name.
func (g *AttributeGroup) Name() string { return g.name }

// Readable adds a check that must pass before each member's own check.
func (g *AttributeGroup) Readable[V bool | func(context.Context) (bool, error)](condition V) *AttributeGroup {
	g.readable = resourceCondition(condition)

	return g
}

// Attributes replaces the group's members.
func (g *AttributeGroup) Attributes(attributes ...*Attribute) *AttributeGroup {
	g.attributes = slices.Clone(attributes)

	return g
}

func (g *AttributeGroup) members(ctx context.Context) ([]*Attribute, bool, error) {
	if g.readable == nil {
		return g.attributes, true, nil
	}
	allowed, err := g.readable(ctx)

	return g.attributes, allowed, err
}

func resourceCondition[V bool | func(context.Context) (bool, error)](condition V) func(context.Context) (bool, error) {
	if fixed, ok := any(condition).(bool); ok {
		return func(context.Context) (bool, error) { return fixed, nil }
	}
	callback := any(condition).(func(context.Context) (bool, error))
	if callback == nil {
		panic("filament: expected a resource condition, not nil")
	}

	return callback
}

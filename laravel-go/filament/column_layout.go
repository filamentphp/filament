package filament

import (
	"errors"
	"fmt"
	"maps"
	"slices"
)

// ColumnLayout is a data column or a group of columns in a table row.
type ColumnLayout interface {
	layoutBase() *columnLayoutSettings
}

type columnLayoutSettings struct {
	group                   *columnGroup
	hidden                  Prop[bool]
	visible, grow           *Prop[bool]
	visibleFrom, hiddenFrom Prop[Breakpoint]
	span                    map[string]any
}

type columnLayoutBase[Self any] struct {
	self   Self
	layout columnLayoutSettings
}

type layoutVisibility interface {
	bool | func(*Context) (bool, error) | func(*Context, *Record) (bool, error)
}

type layoutFlag interface {
	bool | func(*Context) (bool, error) | func(*Context, Record) (bool, error)
}

type layoutBreakpoint interface {
	Breakpoint | func(*Context) (Breakpoint, error) | func(*Context, *Record) (Breakpoint, error)
}

// Hidden omits the column or group. A *Record callback receives nil for
// table-wide visibility, sorting and search, then the projected row for cells.
func (c *columnLayoutBase[Self]) Hidden[V layoutVisibility](condition V) Self {
	c.layout.hidden = layoutProp[bool](condition)

	return c.self
}

// Visible restricts visibility independently of Hidden.
func (c *columnLayoutBase[Self]) Visible[V layoutVisibility](condition V) Self {
	c.layout.visible = new(layoutProp[bool](condition))

	return c.self
}

// VisibleFrom hides the content below a viewport width, not from the response.
func (c *columnLayoutBase[Self]) VisibleFrom[V layoutBreakpoint](breakpoint V) Self {
	c.layout.visibleFrom = layoutProp[Breakpoint](breakpoint)

	return c.self
}

// WithoutVisibleFrom removes the lower viewport bound.
func (c *columnLayoutBase[Self]) WithoutVisibleFrom() Self {
	c.layout.visibleFrom = Prop[Breakpoint]{}

	return c.self
}

// HiddenFrom hides the content at and above a viewport width.
func (c *columnLayoutBase[Self]) HiddenFrom[V layoutBreakpoint](breakpoint V) Self {
	c.layout.hiddenFrom = layoutProp[Breakpoint](breakpoint)

	return c.self
}

// WithoutHiddenFrom removes the upper viewport bound.
func (c *columnLayoutBase[Self]) WithoutHiddenFrom() Self {
	c.layout.hiddenFrom = Prop[Breakpoint]{}

	return c.self
}

// Grow controls whether this child fills available space in a split, and
// whether a column without a width takes the spare width of a table without
// a columns layout. A heading has no record, so a callback that takes one
// fails there.
func (c *columnLayoutBase[Self]) Grow[V layoutFlag](condition V) Self {
	c.layout.grow = new(layoutProp[bool](condition))

	return c.self
}

// WithoutGrow restores the default of growing to fill available space in a
// split, and not in a table's headings.
func (c *columnLayoutBase[Self]) WithoutGrow() Self {
	c.layout.grow = nil

	return c.self
}

// ColumnSpan updates this child's span in its parent grid.
func (c *columnLayoutBase[Self]) ColumnSpan[V int | ColumnSpans](span V) Self {
	values, err := gridValues("columnSpan", span)
	if err != nil {
		panic(err)
	}
	if c.layout.span == nil {
		c.layout.span = values
	} else {
		maps.Copy(c.layout.span, values)
	}

	return c.self
}

// ColumnSpanFull spans the full grid by default, retaining larger breakpoints.
func (c *columnLayoutBase[Self]) ColumnSpanFull() Self {
	return c.ColumnSpan(ColumnSpans{"default": {Full: true}})
}

func (c *columnLayoutBase[Self]) layoutBase() *columnLayoutSettings { return &c.layout }

type columnGroup struct {
	kind            string
	children        []ColumnLayout
	collapsible     bool
	collapsed       Prop[bool]
	extraAttributes []Prop[map[string]string]
	from            Prop[Breakpoint]
	space           anyProp
	alignment       Prop[Alignment]
	columns         Columns
}

type columnGroupBase[Self any] struct {
	columnLayoutBase[Self]
}

func newColumnGroup[Self any](self Self, kind string, children []ColumnLayout) columnGroupBase[Self] {
	group := &columnGroup{kind: kind, children: slices.Clone(children), collapsed: fixed(true)}

	return columnGroupBase[Self]{columnLayoutBase[Self]{self: self, layout: columnLayoutSettings{group: group}}}
}

// Schema replaces the group's columns and nested layouts.
func (c *columnGroupBase[Self]) Schema(children ...ColumnLayout) Self {
	return c.Components(children...)
}

// Components replaces the group's children in display order.
func (c *columnGroupBase[Self]) Components(children ...ColumnLayout) Self {
	c.layout.group.children = slices.Clone(children)

	return c.self
}

// Collapsible toggles the disclosure, initially closed by default.
func (c *columnGroupBase[Self]) Collapsible(condition bool) Self {
	c.layout.group.collapsible = condition

	return c.self
}

// Collapsed enables the disclosure and sets its initial state for each row.
func (c *columnGroupBase[Self]) Collapsed[V layoutFlag](condition V) Self {
	c.layout.group.collapsed = layoutProp[bool](condition)

	return c.Collapsible(true)
}

type layoutAttributes interface {
	map[string]string | func(*Context) (map[string]string, error) | func(*Context, Record) (map[string]string, error)
}

// ExtraAttributes replaces the HTML attributes of the group's outer element.
func (c *columnGroupBase[Self]) ExtraAttributes[V layoutAttributes](attributes V) Self {
	c.layout.group.extraAttributes = nil

	return c.MergeExtraAttributes(attributes)
}

// MergeExtraAttributes adds attributes, joining successive class values.
func (c *columnGroupBase[Self]) MergeExtraAttributes[V layoutAttributes](attributes V) Self {
	group := c.layout.group
	group.extraAttributes = append(group.extraAttributes, layoutProp[map[string]string](attributes))

	return c.self
}

func layoutProp[T any](value any) Prop[T] {
	switch setting := value.(type) {
	case func(*Context, Record) (T, error):
		if setting == nil {
			panic("filament: a column layout setting takes a callback, not nil")
		}

		return NewProp[T](func(ctx *Context) (T, error) {
			row := ctx.where.tableLayout.record
			if row == nil {
				var zero T

				return zero, errors.New("filament: a column heading setting cannot take a record")
			}

			return setting(ctx, cloneValue(*row).(Record))
		})
	case func(*Context, *Record) (T, error):
		if setting == nil {
			panic("filament: a column layout setting takes a callback, not nil")
		}

		return NewProp[T](func(ctx *Context) (T, error) {
			return setting(ctx, cloneValue(ctx.where.tableLayout.record).(*Record))
		})
	case map[string]string:
		value = maps.Clone(setting)
	}

	return NewProp[T](value)
}

func (s *columnLayoutSettings) isHidden(ctx *Context) (bool, error) {
	hidden, err := s.hidden.Resolve(ctx)
	if err != nil || hidden || s.visible == nil {
		return hidden, err
	}
	visible, err := s.visible.Resolve(ctx)

	return !visible, err
}

func (s *columnLayoutSettings) hasDynamicBreakpoints() bool {
	return s.visibleFrom.hasCallback() || s.hiddenFrom.hasCallback()
}

func (s *columnLayoutSettings) visibilityProps(ctx *Context, props map[string]any) error {
	if err := layoutBreakpointProp(ctx, props, "visibleFrom", s.visibleFrom); err != nil {
		return err
	}

	return layoutBreakpointProp(ctx, props, "hiddenFrom", s.hiddenFrom)
}

func (s *columnLayoutSettings) props(ctx *Context, props map[string]any) error {
	if err := s.visibilityProps(ctx, props); err != nil {
		return err
	}
	if s.grow != nil {
		grow, err := s.grow.Resolve(ctx)
		if err != nil {
			return err
		}
		if !grow {
			props["grow"] = false
		}
	}
	if len(s.span) > 0 {
		props["columnSpan"] = s.span
	}
	if s.group != nil {
		return s.group.props(ctx, props)
	}

	return nil
}

func (g *columnGroup) props(ctx *Context, props map[string]any) error {
	props["type"] = g.kind
	if g.collapsible {
		collapsed, err := g.collapsed.Resolve(ctx)
		if err != nil {
			return err
		}
		props["collapsed"] = collapsed
	}
	if len(g.extraAttributes) > 0 {
		attributes, err := resolveAttributes(ctx, g.extraAttributes)
		if err != nil {
			return err
		}
		if len(attributes) > 0 {
			props["extraAttributes"] = attributes
		}
	}
	if len(g.columns) > 0 {
		props["columns"] = g.columns
	}
	if g.space != nil {
		space, _, err := g.space.resolveProp(ctx)
		if err != nil {
			return err
		}
		props["space"] = space
	}
	alignment, err := g.alignment.Resolve(ctx)
	if err != nil {
		return err
	}
	if alignment != "" {
		props["alignment"] = alignment
	}

	return layoutBreakpointProp(ctx, props, "from", g.from)
}

func layoutBreakpointProp(ctx *Context, props map[string]any, name string, setting Prop[Breakpoint]) error {
	breakpoint, err := setting.Resolve(ctx)
	if err != nil || breakpoint == "" {
		return err
	}
	if !breakpoint.valid() {
		return fmt.Errorf("filament: unsupported breakpoint %q", breakpoint)
	}
	props[name] = breakpoint

	return nil
}

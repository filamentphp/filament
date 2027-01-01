package filament

import (
	"fmt"
	"slices"
)

// ColumnGroup shows one heading over several adjacent columns. List it in
// [Table.Columns]. In a table with a columns layout, it contributes only its
// columns.
type ColumnGroup struct {
	columnHeading[*ColumnGroup]
	label   Prop[string]
	columns []Column
}

var _ ColumnLayout = (*ColumnGroup)(nil)

// NewColumnGroup shows the label over the columns.
func NewColumnGroup(label string, columns ...Column) *ColumnGroup {
	group := &ColumnGroup{label: fixed(label)}
	group.owner = group

	return group.Columns(columns...)
}

// Label changes the group's heading.
func (g *ColumnGroup) Label[V string | func(ctx *Context) (string, error)](label V) *ColumnGroup {
	g.label = NewProp[string](label)

	return g
}

// Columns replaces the group's columns in display order.
func (g *ColumnGroup) Columns(columns ...Column) *ColumnGroup {
	g.columns = slices.Clone(columns)

	return g
}

// The table lists a group's columns in its place, so the group has no layout
// settings of its own.
func (g *ColumnGroup) layoutBase() *columnLayoutSettings { return nil }

func (g *ColumnGroup) headerProps(ctx *Context) (map[string]any, error) {
	label, err := g.label.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	props := map[string]any{"label": label}

	return props, g.heading.props(ctx, props)
}

// columnHeading holds the settings a column's heading shares with a group's.
// They apply to the whole table, so their callbacks never receive a record.
type columnHeading[Self any] struct {
	owner   Self
	heading headingSettings
}

type headingSettings struct {
	alignment  Prop[Alignment]
	wrapHeader Prop[bool]
}

// Alignment aligns the heading and, for a column, its cells.
func (h *columnHeading[Self]) Alignment[V Alignment | func(ctx *Context) (Alignment, error)](alignment V) Self {
	h.heading.alignment = NewProp[Alignment](alignment)

	return h.owner
}

// AlignStart aligns to the start of the reading direction, as by default.
func (h *columnHeading[Self]) AlignStart() Self { return h.Alignment(AlignmentStart) }

// AlignCenter centers the content.
func (h *columnHeading[Self]) AlignCenter() Self { return h.Alignment(AlignmentCenter) }

// AlignEnd aligns to the end of the reading direction.
func (h *columnHeading[Self]) AlignEnd() Self { return h.Alignment(AlignmentEnd) }

// AlignLeft aligns to the left, whatever the reading direction.
func (h *columnHeading[Self]) AlignLeft() Self { return h.Alignment(AlignmentLeft) }

// AlignRight aligns to the right, whatever the reading direction.
func (h *columnHeading[Self]) AlignRight() Self { return h.Alignment(AlignmentRight) }

// AlignJustify justifies the content.
func (h *columnHeading[Self]) AlignJustify() Self { return h.Alignment(AlignmentJustify) }

// AlignBetween spreads the content with space between.
func (h *columnHeading[Self]) AlignBetween() Self { return h.Alignment(AlignmentBetween) }

// WrapHeader lets a long heading wrap onto several lines instead of staying
// on one.
func (h *columnHeading[Self]) WrapHeader[V bool | func(ctx *Context) (bool, error)](condition V) Self {
	h.heading.wrapHeader = NewProp[bool](condition)

	return h.owner
}

func (h *columnHeading[Self]) headingBase() *headingSettings { return &h.heading }

func (s *headingSettings) props(ctx *Context, props map[string]any) error {
	alignment, err := s.alignment.Resolve(ctx)
	if err != nil {
		return err
	}
	switch alignment {
	case "", AlignmentStart:
	case AlignmentCenter, AlignmentEnd, AlignmentLeft, AlignmentRight, AlignmentJustify, AlignmentBetween:
		props["alignment"] = alignment
	default:
		return fmt.Errorf("filament: unsupported column alignment %q", alignment)
	}
	wrap, err := s.wrapHeader.Resolve(ctx)
	if err != nil {
		return err
	}
	if wrap {
		props["wrapHeader"] = true
	}

	return nil
}

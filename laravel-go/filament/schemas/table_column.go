package schemas

import (
	"fmt"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
)

// TableColumn describes a header in a repeater or repeatable entry table.
type TableColumn struct {
	props tableColumnProps
}

// TableColumns snapshots the headers in item schema order.
type TableColumns []tableColumnProps

type tableColumnProps struct {
	Label             string                     `json:"label"`
	HiddenHeaderLabel bool                       `json:"hiddenHeaderLabel"`
	Required          bool                       `json:"required,omitzero"`
	WrapHeader        bool                       `json:"wrapHeader"`
	Alignment         filament.Alignment         `json:"alignment"`
	VerticalAlignment filament.VerticalAlignment `json:"verticalAlignment"`
	Width             *string                    `json:"width"`
}

// NewTableColumns checks each heading, rejecting zero-value columns.
func NewTableColumns(columns []TableColumn) TableColumns {
	headers := make(TableColumns, len(columns))
	for index, column := range columns {
		if column.props.Label == "" {
			panic("filament: table columns require a nonblank label")
		}
		headers[index] = column.props
	}

	return headers
}

// ValidateItemSchema requires one column per immediate component in table mode.
func (c TableColumns) ValidateItemSchema(componentCount int) error {
	if len(c) > 0 && len(c) != componentCount {
		return fmt.Errorf("filament: table has %d columns but %d item components", len(c), componentCount)
	}

	return nil
}

// NewTableColumn creates a column aligned to the start and top with a nonblank heading.
func NewTableColumn(label string) TableColumn {
	if strings.TrimSpace(label) == "" {
		panic("filament: table columns require a nonblank label")
	}

	return TableColumn{props: tableColumnProps{Label: label, Alignment: filament.AlignmentStart, VerticalAlignment: filament.VerticalAlignmentStart}}
}

// HiddenHeaderLabel visually hides the heading without removing its accessible name.
func (c TableColumn) HiddenHeaderLabel(hidden bool) TableColumn {
	c.props.HiddenHeaderLabel = hidden

	return c
}

// MarkAsRequired marks the heading without changing field validation.
func (c TableColumn) MarkAsRequired(required bool) TableColumn {
	c.props.Required = required

	return c
}

// WrapHeader lets long headings wrap onto multiple lines.
func (c TableColumn) WrapHeader(wrap bool) TableColumn {
	c.props.WrapHeader = wrap

	return c
}

// Alignment sets the horizontal alignment of the heading.
func (c TableColumn) Alignment(alignment filament.Alignment) TableColumn {
	switch alignment {
	case filament.AlignmentStart, filament.AlignmentLeft, filament.AlignmentCenter, filament.AlignmentEnd,
		filament.AlignmentRight, filament.AlignmentJustify, filament.AlignmentBetween:
		c.props.Alignment = alignment
	default:
		panic("filament: unsupported table column alignment")
	}

	return c
}

// AlignStart aligns the heading to the start, as by default. Like the other
// shortcuts, it replaces any earlier alignment.
func (c TableColumn) AlignStart() TableColumn { return c.Alignment(filament.AlignmentStart) }

// AlignCenter centers the heading.
func (c TableColumn) AlignCenter() TableColumn { return c.Alignment(filament.AlignmentCenter) }

// AlignEnd aligns the heading to the end.
func (c TableColumn) AlignEnd() TableColumn { return c.Alignment(filament.AlignmentEnd) }

// AlignLeft aligns the heading to the left, whatever the text direction.
func (c TableColumn) AlignLeft() TableColumn { return c.Alignment(filament.AlignmentLeft) }

// AlignRight aligns the heading to the right, whatever the text direction.
func (c TableColumn) AlignRight() TableColumn { return c.Alignment(filament.AlignmentRight) }

// AlignJustify stretches the heading.
func (c TableColumn) AlignJustify() TableColumn { return c.Alignment(filament.AlignmentJustify) }

// AlignBetween spreads the heading across the column.
func (c TableColumn) AlignBetween() TableColumn { return c.Alignment(filament.AlignmentBetween) }

// VerticalAlignment sets where the column's cells sit vertically.
func (c TableColumn) VerticalAlignment(alignment filament.VerticalAlignment) TableColumn {
	switch alignment {
	case filament.VerticalAlignmentStart, filament.VerticalAlignmentCenter, filament.VerticalAlignmentEnd:
		c.props.VerticalAlignment = alignment
	default:
		panic("filament: unsupported table column vertical alignment")
	}

	return c
}

// VerticallyAlignStart puts the cells at the top, as by default. Like the
// other shortcuts, it replaces any earlier vertical alignment.
func (c TableColumn) VerticallyAlignStart() TableColumn {
	return c.VerticalAlignment(filament.VerticalAlignmentStart)
}

// VerticallyAlignCenter puts the cells in the middle.
func (c TableColumn) VerticallyAlignCenter() TableColumn {
	return c.VerticalAlignment(filament.VerticalAlignmentCenter)
}

// VerticallyAlignEnd puts the cells at the bottom.
func (c TableColumn) VerticallyAlignEnd() TableColumn {
	return c.VerticalAlignment(filament.VerticalAlignmentEnd)
}

// Width sets the width: pixels as an int, such as 200, or a CSS width as a
// string, such as "12rem". 0 or an empty string restores automatic sizing.
func (c TableColumn) Width[V int | string](width V) TableColumn {
	c.props.Width = nil
	switch width := any(width).(type) {
	case int:
		if width > 0 {
			pixels := strconv.Itoa(width) + "px"
			c.props.Width = &pixels
		}
	case string:
		if strings.TrimSpace(width) != "" {
			c.props.Width = &width
		}
	}

	return c
}

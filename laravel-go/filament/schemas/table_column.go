package schemas

import (
	"fmt"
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
	Label             string             `json:"label"`
	HiddenHeaderLabel bool               `json:"hiddenHeaderLabel"`
	Required          bool               `json:"required,omitzero"`
	WrapHeader        bool               `json:"wrapHeader"`
	Alignment         filament.Alignment `json:"alignment"`
	Width             *string            `json:"width"`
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

// NewTableColumn creates a start-aligned column with a nonblank heading.
func NewTableColumn(label string) TableColumn {
	if strings.TrimSpace(label) == "" {
		panic("filament: table columns require a nonblank label")
	}

	return TableColumn{props: tableColumnProps{Label: label, Alignment: filament.AlignmentStart}}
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

// Width sets the CSS width. An empty string restores automatic sizing.
func (c TableColumn) Width(width string) TableColumn {
	c.props.Width = nil
	if strings.TrimSpace(width) != "" {
		c.props.Width = &width
	}

	return c
}

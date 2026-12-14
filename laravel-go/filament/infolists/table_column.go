package infolists

import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
)

// TableColumn describes one header in a [RepeatableEntry] table.
type TableColumn struct {
	props tableColumnProps
}

type tableColumnProps struct {
	Label             string             `json:"label"`
	HiddenHeaderLabel bool               `json:"hiddenHeaderLabel"`
	WrapHeader        bool               `json:"wrapHeader"`
	Alignment         filament.Alignment `json:"alignment"`
	Width             *string            `json:"width"`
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

// WrapHeader lets long headings wrap onto multiple lines.
func (c TableColumn) WrapHeader(wrap bool) TableColumn {
	c.props.WrapHeader = wrap

	return c
}

// Alignment sets the horizontal alignment of the heading.
func (c TableColumn) Alignment(alignment filament.Alignment) TableColumn {
	switch alignment {
	case filament.AlignmentStart, filament.AlignmentCenter, filament.AlignmentEnd:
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

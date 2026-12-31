package tables

import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/enums"
)

// TextColumn displays an attribute or computed value as text or badges.
type TextColumn struct {
	filament.ColumnBase[*TextColumn]
	badge filament.Prop[bool]
	style enums.Style
}

var _ filament.Column = (*TextColumn)(nil)

// NewTextColumn binds the cell to the attribute with this name.
func NewTextColumn(name string) *TextColumn {
	column := &TextColumn{}
	column.ColumnBase = filament.NewColumnBase(column, "text-column", name)

	return column
}

// NewTextColumnFromAttribute binds the cell to the case's attribute, with the
// attribute's label and sortability.
func NewTextColumnFromAttribute(attributeCase filament.HasAttribute) *TextColumn {
	return filament.FromAttribute(attributeCase, NewTextColumn)
}

// NewTextColumnFromPivotAttribute shows a value on each row's link to the
// relation manager's owner, such as a member's role on a team, named
// pivot.{name}, with its attribute's label and sortability. The attribute's
// view check gets the owner as its subject. Without access, or outside a
// many-to-many relation manager, the column is hidden and can't be sorted or
// searched.
func NewTextColumnFromPivotAttribute(attributeCase filament.HasAttribute) *TextColumn {
	return filament.FromPivotAttribute(attributeCase, NewTextColumn)
}

// Badge displays each value as a badge.
func (c *TextColumn) Badge[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](badge V) *TextColumn {
	c.badge = filament.NewProp[bool](badge)

	return c
}

// Color overrides each value's color.
func (c *TextColumn) Color[V filament.Color | func(*filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *TextColumn {
	c.style.Color, c.style.WithoutColor = filament.NewProp[filament.Color](color), false

	return c
}

// WithoutColor suppresses the enum's color.
func (c *TextColumn) WithoutColor() *TextColumn {
	c.style.Color, c.style.WithoutColor = filament.Prop[filament.Color]{}, true

	return c
}

// Icon overrides each value's icon.
func (c *TextColumn) Icon[V string | func(*filament.Context) (string, error) | filament.Expression[string]](icon V) *TextColumn {
	c.style.Icon, c.style.WithoutIcon = filament.NewProp[string](icon), false

	return c
}

// WithoutIcon suppresses the enum's icon.
func (c *TextColumn) WithoutIcon() *TextColumn {
	c.style.Icon, c.style.WithoutIcon = filament.Prop[string]{}, true

	return c
}

// Props resolves the badge setting once for the whole cell.
func (c *TextColumn) Props(ctx *filament.Context, _ any) (map[string]any, error) {
	badge, err := c.badge.Resolve(ctx)
	props := map[string]any{}
	if badge {
		props["badge"] = true
	}

	return props, err
}

// ItemProps styles the original item even when a formatter changes its text.
func (c *TextColumn) ItemProps(ctx *filament.Context, state any, formatted bool, options []filament.SelectOption) (map[string]any, error) {
	value, label := enums.Resolve(ctx, enums.Indirect(ctx.ColumnState()), options)
	color, icon, err := c.style.Resolve(ctx, value, "text column")
	if err != nil {
		return nil, err
	}
	state = enums.Indirect(state)
	if formatted {
		_, label = enums.Resolve(ctx, state, nil)
	}
	if label != "" {
		state = label
	}
	props := map[string]any{"state": state}
	if color != "" {
		props["color"] = color
	}
	if icon != "" {
		props["icon"] = icon
	}

	return props, nil
}

// NormalizeColumnState displays native times in their own time zone.
func (c *TextColumn) NormalizeColumnState(state any) any {
	if value, ok := state.(time.Time); ok {
		return value.Format(time.DateTime)
	}

	return enums.Indirect(state)
}

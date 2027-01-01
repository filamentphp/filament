package tables

import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/enums"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// IconColumn displays a value, or each item of a list, as an icon. A bool
// value, or any value once Boolean is set, shows a check or a cross. Other
// values need an icon from Icon or their enum, and display nothing without
// one.
type IconColumn struct {
	filament.ColumnBase[*IconColumn]

	style              enums.Style
	boolean            *filament.Prop[bool]
	whenTrue           booleanIcon
	whenFalse          booleanIcon
	size               filament.Prop[filament.IconSize]
	tooltip            filament.Prop[string]
	wrap               filament.Prop[bool]
	listWithLineBreaks filament.Prop[bool]
}

type booleanIcon struct {
	icon        filament.Prop[string]
	withoutIcon bool
	color       filament.Prop[filament.Color]
}

var _ filament.Column = (*IconColumn)(nil)

// NewIconColumn binds the cell to the attribute with this name.
func NewIconColumn(name string) *IconColumn {
	column := &IconColumn{}
	column.ColumnBase = filament.NewColumnBase(column, "icon-column", name)

	return column
}

// NewIconColumnFromAttribute binds the cell to the case's attribute, with the
// attribute's label, sortability and enum choices.
func NewIconColumnFromAttribute(attributeCase filament.HasAttribute) *IconColumn {
	return filament.FromAttribute(attributeCase, NewIconColumn)
}

// NewIconColumnFromPivotAttribute shows a value on each row's link to the
// relation manager's owner, named pivot.{name}, as
// [NewTextColumnFromPivotAttribute] does.
func NewIconColumnFromPivotAttribute(attributeCase filament.HasAttribute) *IconColumn {
	return filament.FromPivotAttribute(attributeCase, NewIconColumn)
}

// Icon sets each value's icon, overriding the enum's and the boolean check or
// cross. For a list, the callback runs for each item.
func (c *IconColumn) Icon[V string | func(*filament.Context) (string, error) | filament.Expression[string]](icon V) *IconColumn {
	c.style.Icon, c.style.WithoutIcon = filament.NewProp[string](icon), false

	return c
}

// WithoutIcon suppresses the enum's icon.
func (c *IconColumn) WithoutIcon() *IconColumn {
	c.style.Icon, c.style.WithoutIcon = filament.Prop[string]{}, true

	return c
}

// Color sets each value's color, overriding the enum's and the boolean
// colors. For a list, the callback runs for each item.
func (c *IconColumn) Color[V filament.Color | func(*filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *IconColumn {
	c.style.Color, c.style.WithoutColor = filament.NewProp[filament.Color](color), false

	return c
}

// WithoutColor suppresses the enum's color.
func (c *IconColumn) WithoutColor() *IconColumn {
	c.style.Color, c.style.WithoutColor = filament.Prop[filament.Color]{}, true

	return c
}

// Size sets each icon's size. The browser defaults to [filament.IconSizeLarge].
func (c *IconColumn) Size[V filament.IconSize | func(*filament.Context) (filament.IconSize, error) | filament.Expression[filament.IconSize]](size V) *IconColumn {
	c.size = filament.NewProp[filament.IconSize](size)

	return c
}

// Boolean sets whether each value shows a check or a cross by its truth.
// Without it, only bool values do.
func (c *IconColumn) Boolean[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](condition V) *IconColumn {
	c.boolean = new(filament.NewProp[bool](condition))

	return c
}

// TrueIcon enables boolean mode and replaces the check icon.
func (c *IconColumn) TrueIcon[V string | func(*filament.Context) (string, error) | filament.Expression[string]](icon V) *IconColumn {
	c.whenTrue.icon, c.whenTrue.withoutIcon = filament.NewProp[string](icon), false

	return c.Boolean(true)
}

// WithoutTrueIcon enables boolean mode and shows no icon for true values.
func (c *IconColumn) WithoutTrueIcon() *IconColumn {
	c.whenTrue.icon, c.whenTrue.withoutIcon = filament.Prop[string]{}, true

	return c.Boolean(true)
}

// FalseIcon enables boolean mode and replaces the cross icon.
func (c *IconColumn) FalseIcon[V string | func(*filament.Context) (string, error) | filament.Expression[string]](icon V) *IconColumn {
	c.whenFalse.icon, c.whenFalse.withoutIcon = filament.NewProp[string](icon), false

	return c.Boolean(true)
}

// WithoutFalseIcon enables boolean mode and shows no icon for false values.
func (c *IconColumn) WithoutFalseIcon() *IconColumn {
	c.whenFalse.icon, c.whenFalse.withoutIcon = filament.Prop[string]{}, true

	return c.Boolean(true)
}

// TrueColor enables boolean mode and replaces the success color.
func (c *IconColumn) TrueColor[V filament.Color | func(*filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *IconColumn {
	c.whenTrue.color = filament.NewProp[filament.Color](color)

	return c.Boolean(true)
}

// WithoutTrueColor enables boolean mode and restores the success color.
func (c *IconColumn) WithoutTrueColor() *IconColumn { return c.TrueColor(filament.Color("")) }

// FalseColor enables boolean mode and replaces the danger color.
func (c *IconColumn) FalseColor[V filament.Color | func(*filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *IconColumn {
	c.whenFalse.color = filament.NewProp[filament.Color](color)

	return c.Boolean(true)
}

// WithoutFalseColor enables boolean mode and restores the danger color.
func (c *IconColumn) WithoutFalseColor() *IconColumn { return c.FalseColor(filament.Color("")) }

// Tooltip sets the text shown when the user hovers over each icon. For a
// list, the callback runs for each item. Blank text removes the tooltip.
func (c *IconColumn) Tooltip[V string | func(*filament.Context) (string, error) | filament.Expression[string]](tooltip V) *IconColumn {
	c.tooltip = filament.NewProp[string](tooltip)

	return c
}

// Wrap sets whether a list of icons wraps onto more lines, false by default.
func (c *IconColumn) Wrap[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](wrap V) *IconColumn {
	c.wrap = filament.NewProp[bool](wrap)

	return c
}

// ListWithLineBreaks puts each icon of a list on its own line.
func (c *IconColumn) ListWithLineBreaks[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](lineBreaks V) *IconColumn {
	c.listWithLineBreaks = filament.NewProp[bool](lineBreaks)

	return c
}

// CellProps resolves the icon of the cell's value, or of each item of a list,
// leaving out items that display none. A blank value sends no items.
func (c *IconColumn) CellProps(ctx *filament.Context, state any, options []filament.SelectOption) (map[string]any, error) {
	state = normalizeText(enums.Indirect(columnValue(state)))
	if state == nil {
		return map[string]any{"items": []map[string]any{}}, nil
	}
	ctx = c.ColumnValueContext(ctx, state)

	list, isList := state.([]any)
	if !isList {
		list = []any{state}
	}
	items := make([]map[string]any, 0, len(list))
	for _, value := range list {
		item, err := c.item(ctx, value, options)
		if err != nil {
			return nil, err
		}
		if item != nil {
			items = append(items, item)
		}
	}

	props := map[string]any{"items": items}
	for _, setting := range []struct {
		name string
		prop filament.Prop[bool]
	}{{"wrap", c.wrap}, {"listWithLineBreaks", c.listWithLineBreaks}} {
		enabled, err := setting.prop.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if enabled {
			props[setting.name] = true
		}
	}

	return props, nil
}

// item returns nil when the value displays no icon. A boolean item sends its
// truth, so the browser can choose the default icon, color and text.
func (c *IconColumn) item(ctx *filament.Context, value any, options []filament.SelectOption) (map[string]any, error) {
	ctx = c.ColumnValueContext(ctx, value)
	source, label := enums.Resolve(ctx, value, options)
	_, boolean := value.(bool)
	if c.boolean != nil {
		var err error
		if boolean, err = c.boolean.Resolve(ctx); err != nil {
			return nil, err
		}
	}
	color, icon, err := c.style.Resolve(ctx, source, "icon column")
	if err != nil {
		return nil, err
	}
	truth := wire.Truthy(value)

	if boolean {
		branch := c.whenFalse
		if truth {
			branch = c.whenTrue
		}
		if strings.TrimSpace(icon) == "" {
			if branch.withoutIcon {
				return nil, nil
			}
			if icon, err = branch.icon.Resolve(ctx); err != nil {
				return nil, err
			}
		}
		if color == "" {
			if color, err = branch.color.Resolve(ctx); err != nil {
				return nil, err
			}
			if color != "" {
				if _, err := filament.ColorProp(ctx, filament.NewProp[filament.Color](color), "icon column"); err != nil {
					return nil, err
				}
			}
		}
	} else if strings.TrimSpace(icon) == "" {
		return nil, nil
	}

	item := map[string]any{"state": value}
	switch {
	case boolean:
		item["state"], item["boolean"] = truth, true
	case label != "":
		item["state"] = label
	}
	size, err := c.size.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	// The size is resolved for this item first, since a cell can't send an expression.
	if _, err := filament.IconSizeProp(ctx, filament.NewProp[filament.IconSize](size), "column",
		filament.IconSizeExtraSmall, filament.IconSizeSmall, filament.IconSizeMedium,
		filament.IconSizeLarge, filament.IconSizeExtraLarge, filament.IconSizeTwoExtraLarge); err != nil {
		return nil, err
	}
	tooltip, err := c.tooltip.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	for name, value := range map[string]string{"icon": icon, "color": string(color), "size": string(size), "tooltip": tooltip} {
		if strings.TrimSpace(value) != "" {
			item[name] = value
		}
	}

	return item, nil
}

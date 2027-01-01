package tables

import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/images"
)

// ImageColumn displays a stored image, or a list of them, from their paths on
// a disk or their URLs. The server resolves every setting for each row and
// signs a temporary URL for each private image, since a table reads its
// images from its records or the column's own callbacks, never from the
// browser.
type ImageColumn struct {
	filament.ColumnBase[*ImageColumn]
	imageSettings

	tooltip      filament.Prop[string]
	emptyTooltip filament.Prop[string]
	wrap         filament.Prop[bool]
}

type imageSettings = images.Settings[*ImageColumn]

var _ filament.Column = (*ImageColumn)(nil)

// NewImageColumn binds the cell to the attribute with this name.
func NewImageColumn(name string) *ImageColumn {
	column := &ImageColumn{}
	column.ColumnBase = filament.NewColumnBase(column, "image-column", name)
	column.imageSettings = images.New(column)

	return column
}

// NewImageColumnFromAttribute binds the cell to the case's attribute, with the
// attribute's label and sortability.
func NewImageColumnFromAttribute(attributeCase filament.HasAttribute) *ImageColumn {
	return filament.FromAttribute(attributeCase, NewImageColumn)
}

// NewImageColumnFromPivotAttribute shows a value on each row's link to the
// relation manager's owner, named pivot.{name}, as
// [NewTextColumnFromPivotAttribute] does.
func NewImageColumnFromPivotAttribute(attributeCase filament.HasAttribute) *ImageColumn {
	return filament.FromPivotAttribute(attributeCase, NewImageColumn)
}

// PlaceholderWithoutItems reports that the cell shows its placeholder
// whenever it has no images to show, such as when none of its files exist,
// rather than only when its value is blank.
func (c *ImageColumn) PlaceholderWithoutItems() bool { return true }

// Tooltip sets the text shown when the user hovers over or focuses each
// image. The callback runs for each image. Blank text removes the tooltip.
func (c *ImageColumn) Tooltip[V string | func(*filament.Context) (string, error) | filament.Expression[string]](tooltip V) *ImageColumn {
	c.tooltip = filament.NewProp[string](tooltip)

	return c
}

// EmptyTooltip sets the text shown when the user hovers over or focuses the
// placeholder of a cell without an image. Blank text removes it.
func (c *ImageColumn) EmptyTooltip[V string | func(*filament.Context) (string, error) | filament.Expression[string]](tooltip V) *ImageColumn {
	c.emptyTooltip = filament.NewProp[string](tooltip)

	return c
}

// Wrap sets whether the images wrap onto a new line when they don't fit,
// false by default.
func (c *ImageColumn) Wrap[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](wrap V) *ImageColumn {
	c.wrap = filament.NewProp[bool](wrap)

	return c
}

// CellProps resolves the images of the cell's value, a path or URL or a list
// of them, up to the limit. It sends the settings that differ from the
// browser's defaults.
func (c *ImageColumn) CellProps(ctx *filament.Context, state any, _ []filament.SelectOption) (map[string]any, error) {
	paths, err := images.Normalize(state)
	if err != nil {
		return nil, err
	}
	var every any
	if paths != nil {
		every = paths
	}
	ctx = c.ColumnValueContext(ctx, every)

	resolved, err := images.Props(ctx, &c.imageSettings, paths, images.Display{
		At: func(state any) *filament.Context { return c.ColumnValueContext(ctx, state) },
		ItemProps: func(ctx *filament.Context) (map[string]any, error) {
			tooltip, err := c.tooltip.Resolve(ctx)
			if err != nil || strings.TrimSpace(tooltip) == "" {
				return map[string]any{}, err
			}

			return map[string]any{"tooltip": tooltip}, nil
		},
		CanSign: func(*filament.Context, string) (bool, error) { return true, nil },
	})
	if err != nil {
		return nil, err
	}
	resolved["wrap"] = c.wrap
	if items, _ := resolved["items"].([]map[string]any); len(items) == 0 {
		tooltip, err := c.emptyTooltip.Resolve(c.ColumnValueContext(ctx, nil))
		if err != nil {
			return nil, err
		}
		if strings.TrimSpace(tooltip) != "" {
			resolved["emptyTooltip"] = tooltip
		}
	}

	// A cell can't send an expression, so the server works out each setting.
	prepared, err := filament.PrepareProps(ctx, resolved)
	if err != nil {
		return nil, err
	}
	props := prepared["props"].(map[string]any)
	for name, value := range props {
		if name != "items" && (value == nil || value == false) {
			delete(props, name)
		}
	}

	return props, nil
}

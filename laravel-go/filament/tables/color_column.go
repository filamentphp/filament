package tables

import (
	"reflect"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/numbers"
)

// ColorColumn shows a swatch for a CSS color, or a row of swatches for a
// list of colors. The server sends each value as text without checking it,
// and the browser paints only literal CSS colors.
type ColorColumn struct {
	filament.ColumnBase[*ColorColumn]

	format        func(ctx *filament.Context, state any) (any, error)
	tooltip       filament.Prop[string]
	emptyTooltip  filament.Prop[string]
	wrap          filament.Prop[bool]
	copyable      filament.Prop[bool]
	copyableState filament.Prop[string]
	copyMessage   filament.Prop[string]
	separator     filament.Prop[string]
}

var _ filament.Column = (*ColorColumn)(nil)

// NewColorColumn binds the cell to the attribute with this name.
func NewColorColumn(name string) *ColorColumn {
	column := &ColorColumn{}
	column.ColumnBase = filament.NewColumnBase(column, "color-column", name)

	return column
}

// NewColorColumnFromAttribute binds the cell to the case's attribute, with the
// attribute's label and sortability.
func NewColorColumnFromAttribute(attributeCase filament.HasAttribute) *ColorColumn {
	return filament.FromAttribute(attributeCase, NewColorColumn)
}

// NewColorColumnFromPivotAttribute shows a color on each row's link to the
// relation manager's owner, named pivot.{name}, like
// [NewTextColumnFromPivotAttribute].
func NewColorColumnFromPivotAttribute(attributeCase filament.HasAttribute) *ColorColumn {
	return filament.FromPivotAttribute(attributeCase, NewColorColumn)
}

// FormatStateUsing changes the cell's whole value on the server before it is
// split into colors, without changing its source or ordering.
func (c *ColorColumn) FormatStateUsing(format func(ctx *filament.Context, state any) (any, error)) *ColorColumn {
	if format == nil {
		panic("filament: FormatStateUsing takes a callback, not nil")
	}
	c.format = format

	return c
}

// WithoutFormatStateUsing removes the current format.
func (c *ColorColumn) WithoutFormatStateUsing() *ColorColumn {
	c.format = nil

	return c
}

// Tooltip sets the text shown when the user hovers over or focuses each
// swatch. For a list, the callback runs for each color, which
// [filament.Context.ColumnState] returns. Blank text removes the tooltip.
func (c *ColorColumn) Tooltip[V string | func(*filament.Context) (string, error) | filament.Expression[string]](tooltip V) *ColorColumn {
	c.tooltip = filament.NewProp[string](tooltip)

	return c
}

// EmptyTooltip sets the text shown when the user hovers over or focuses a
// cell without a color. Blank text removes it.
func (c *ColorColumn) EmptyTooltip[V string | func(*filament.Context) (string, error) | filament.Expression[string]](tooltip V) *ColorColumn {
	c.emptyTooltip = filament.NewProp[string](tooltip)

	return c
}

// Wrap sets whether a list's swatches wrap onto more lines when they don't
// fit, false by default.
func (c *ColorColumn) Wrap[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](wrap V) *ColorColumn {
	c.wrap = filament.NewProp[bool](wrap)

	return c
}

// Copyable lets the user click each swatch to copy its color to the clipboard.
func (c *ColorColumn) Copyable[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](copyable V) *ColorColumn {
	c.copyable = filament.NewProp[bool](copyable)

	return c
}

// CopyableState sets the text copied instead of each color. The callback
// runs for each color. Blank text copies the color.
func (c *ColorColumn) CopyableState[V string | func(*filament.Context) (string, error)](state V) *ColorColumn {
	c.copyableState = filament.NewProp[string](state)

	return c
}

// CopyMessage sets the message shown after copying, "Copied" by default.
// Blank text restores it.
func (c *ColorColumn) CopyMessage[V string | func(*filament.Context) (string, error) | filament.Expression[string]](message V) *ColorColumn {
	c.copyMessage = filament.NewProp[string](message)

	return c
}

// Separator splits text state into a list of colors, such as with ",".
// Empty text removes the separator.
func (c *ColorColumn) Separator[V string | func(*filament.Context) (string, error)](separator V) *ColorColumn {
	c.separator = filament.NewProp[string](separator)

	return c
}

// CellProps sends each color as trimmed text. A list keeps its blank items
// as empty swatches, and a cell without any color sends only its state and
// empty tooltip.
func (c *ColorColumn) CellProps(ctx *filament.Context, state any, _ []filament.SelectOption) (map[string]any, error) {
	state = columnValue(state)
	if c.format != nil {
		var err error
		if state, err = c.format(ctx.Clone(), state); err != nil {
			return nil, err
		}
		state = columnValue(state)
	}
	ctx = c.ColumnValueContext(ctx, state)

	colors, isList, err := c.colors(ctx, state)
	if err != nil {
		return nil, err
	}
	filled := false
	for _, color := range colors {
		filled = filled || color != ""
	}
	if !filled {
		return c.emptyProps(ctx)
	}

	props := map[string]any{"state": nil}
	if isList {
		items := make([]map[string]any, len(colors))
		for index, color := range colors {
			if items[index], err = c.item(ctx, color); err != nil {
				return nil, err
			}
		}
		props["items"] = items
	} else if props, err = c.item(ctx, colors[0]); err != nil {
		return nil, err
	}
	wrap, err := c.wrap.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if wrap {
		props["wrap"] = true
	}

	return props, nil
}

// colors returns the cell's colors as trimmed text, with "" for a blank one,
// and whether the cell holds a list.
func (c *ColorColumn) colors(ctx *filament.Context, state any) ([]string, bool, error) {
	if text, isText := state.(string); isText {
		separator, err := c.separator.Resolve(ctx)
		if err != nil || separator == "" {
			return []string{strings.TrimSpace(text)}, false, err
		}
		colors := strings.Split(text, separator)
		for index, color := range colors {
			colors[index] = strings.TrimSpace(color)
		}

		return colors, true, nil
	}

	list := reflect.ValueOf(state)
	// A db.JSON column holds its value in V, the check resource writes use for list columns.
	if list.Kind() == reflect.Struct && list.Type().PkgPath() == "go.laravel.com/db" && strings.HasPrefix(list.Type().Name(), "JSON[") {
		list = reflect.Indirect(list.FieldByName("V"))
	}
	if list.Kind() != reflect.Slice && list.Kind() != reflect.Array {
		color, err := colorText(state)

		return []string{color}, false, err
	}
	colors := make([]string, list.Len())
	for index := range list.Len() {
		var err error
		if colors[index], err = colorText(list.Index(index).Interface()); err != nil {
			return nil, false, err
		}
	}

	return colors, true, nil
}

// emptyProps describes a cell without a color. The table adds its placeholder.
func (c *ColorColumn) emptyProps(ctx *filament.Context) (map[string]any, error) {
	props := map[string]any{"state": nil}
	tooltip, err := c.emptyTooltip.Resolve(c.ColumnValueContext(ctx, nil))
	if err != nil {
		return nil, err
	}
	if strings.TrimSpace(tooltip) != "" {
		props["emptyTooltip"] = tooltip
	}

	return props, nil
}

// item describes one swatch. A blank one has nothing to describe or copy.
func (c *ColorColumn) item(ctx *filament.Context, color string) (map[string]any, error) {
	if color == "" {
		return map[string]any{"state": nil}, nil
	}
	ctx = c.ColumnValueContext(ctx, color)
	item := map[string]any{"state": color}

	tooltip, err := c.tooltip.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if strings.TrimSpace(tooltip) != "" {
		item["tooltip"] = tooltip
	}

	copyable, err := c.copyable.Resolve(ctx)
	if err != nil || !copyable {
		return item, err
	}
	message, err := filament.OrIfBlank(c.copyMessage, localization.Get(ctx, "filament::components/copyable.messages.copied")).Resolve(ctx)
	if err != nil {
		return nil, err
	}
	copyableState, err := c.copyableState.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	item["copyable"], item["copyMessage"] = true, message
	if strings.TrimSpace(copyableState) != "" {
		item["copyableState"] = copyableState
	}

	return item, nil
}

// colorText returns a value as trimmed text, reading an enum as its value
// and a boolean as Laravel PHP casts it.
func colorText(value any) (string, error) {
	value = columnValue(value)
	if flag, isBool := value.(bool); isBool {
		if flag {
			return "1", nil
		}

		return "", nil
	}
	if text := reflect.ValueOf(value); text.Kind() == reflect.String {
		return strings.TrimSpace(text.String()), nil
	}
	text, err := numbers.Text(value)

	return strings.TrimSpace(text), err
}

package tables

import (
	"fmt"
	"maps"
	"reflect"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/enums"
	"github.com/filamentphp/filament-laravel-go/internal/text"
)

// TextColumn displays an attribute or computed value as text or badges,
// formatted like a text entry. Formatting changes only the displayed text:
// sorting, searching and filtering use the record's value.
type TextColumn struct {
	filament.ColumnBase[*TextColumn]
	text.Formatting[*TextColumn]

	formatting         *text.Settings
	style              enums.Style
	tooltip            filament.Prop[string]
	wrap               filament.Prop[bool]
	listWithLineBreaks filament.Prop[bool]
	descriptionAbove   any
	descriptionBelow   any
}

var _ filament.Column = (*TextColumn)(nil)

// NewTextColumn binds the cell to the attribute with this name.
func NewTextColumn(name string) *TextColumn {
	column := &TextColumn{}
	column.ColumnBase = filament.NewColumnBase(column, "text-column", name)
	column.Formatting, column.formatting = text.New(column, text.Options{
		Component: fmt.Sprintf("text column %q", name),
		Kind:      "text column",
		State:     (*filament.Context).ColumnState,
		Tooltip:   func(tooltip func(ctx *filament.Context) (string, error)) { column.Tooltip(tooltip) },
	})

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

// FormatStateUsing formats each value on the server as text, an enum or
// [filament.HTMLString], without changing its source or ordering. The
// callback receives the value itself, such as one item of a list, which
// [filament.Context.ColumnState] also returns. Each format replaces the last.
func (c *TextColumn) FormatStateUsing(format func(ctx *filament.Context, state any) (any, error)) *TextColumn {
	if format == nil {
		panic("filament: FormatStateUsing takes a callback, not nil")
	}
	c.formatting.FormatStateUsing(format)

	return c
}

// WithoutFormatStateUsing removes the current format, including a date or number format.
func (c *TextColumn) WithoutFormatStateUsing() *TextColumn {
	c.formatting.FormatStateUsing(nil)

	return c
}

// Color overrides each value's color. For a list, the callback runs for each item.
func (c *TextColumn) Color[V filament.Color | func(*filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *TextColumn {
	c.style.Color, c.style.WithoutColor = filament.NewProp[filament.Color](color), false

	return c
}

// WithoutColor suppresses the enum's color.
func (c *TextColumn) WithoutColor() *TextColumn {
	c.style.Color, c.style.WithoutColor = filament.Prop[filament.Color]{}, true

	return c
}

// Icon overrides each value's icon. For a list, the callback runs for each item.
func (c *TextColumn) Icon[V string | func(*filament.Context) (string, error) | filament.Expression[string]](icon V) *TextColumn {
	c.style.Icon, c.style.WithoutIcon = filament.NewProp[string](icon), false

	return c
}

// WithoutIcon suppresses the enum's icon.
func (c *TextColumn) WithoutIcon() *TextColumn {
	c.style.Icon, c.style.WithoutIcon = filament.Prop[string]{}, true

	return c
}

// Tooltip sets the text shown when the user hovers over each value. For a
// list, the callback runs for each item. It replaces a date tooltip, and
// blank text removes the tooltip.
func (c *TextColumn) Tooltip[V string | func(*filament.Context) (string, error) | filament.Expression[string]](tooltip V) *TextColumn {
	c.tooltip = filament.NewProp[string](tooltip)

	return c
}

// Wrap sets whether the text wraps instead of being truncated, false by default.
func (c *TextColumn) Wrap[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](wrap V) *TextColumn {
	c.wrap = filament.NewProp[bool](wrap)

	return c
}

// ListWithLineBreaks puts each item of a list on its own line.
func (c *TextColumn) ListWithLineBreaks[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](lineBreaks V) *TextColumn {
	c.listWithLineBreaks = filament.NewProp[bool](lineBreaks)

	return c
}

// Description sets smaller text below the value. A callback can read the
// row with [filament.Context.ColumnRecord]. Each call replaces the
// description below, and blank text removes it.
func (c *TextColumn) Description[V string | filament.HTMLString | func(*filament.Context) (string, error) | func(*filament.Context) (filament.HTMLString, error)](description V) *TextColumn {
	c.descriptionBelow = filament.TextContentProp(description)

	return c
}

// DescriptionAbove sets smaller text above the value, like [TextColumn.Description].
// Each call replaces the description above, and blank text removes it.
func (c *TextColumn) DescriptionAbove[V string | filament.HTMLString | func(*filament.Context) (string, error) | func(*filament.Context) (filament.HTMLString, error)](description V) *TextColumn {
	c.descriptionAbove = filament.TextContentProp(description)

	return c
}

// CellProps formats the cell's value, or each item of a list, leaving out
// settings at the browser's default. A blank cell sends only its state.
func (c *TextColumn) CellProps(ctx *filament.Context, state any, options []filament.SelectOption) (map[string]any, error) {
	state, err := c.formatting.Split(ctx, enums.Indirect(columnValue(state)))
	if err != nil {
		return nil, err
	}
	state = normalizeText(state)
	if state == nil {
		return map[string]any{"state": nil}, nil
	}
	ctx = c.ColumnValueContext(ctx, state)

	props := map[string]any{}
	display, err := c.formatting.Props(ctx, props, c.listWithLineBreaks, false)
	if err != nil {
		return nil, err
	}
	wrap, err := c.wrap.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if wrap {
		props["wrap"] = true
	}
	if err := descriptionProp(ctx, props, "descriptionAbove", c.descriptionAbove); err != nil {
		return nil, err
	}
	if err := descriptionProp(ctx, props, "descriptionBelow", c.descriptionBelow); err != nil {
		return nil, err
	}

	list, isList := state.([]any)
	if !isList {
		item, err := c.item(ctx, state, display.HTML, options)
		if err != nil {
			return nil, err
		}
		maps.Copy(props, item)

		return props, nil
	}
	if list, err = c.formatting.LimitList(ctx, props, list, display); err != nil {
		return nil, err
	}
	items := make([]map[string]any, len(list))
	for index, value := range list {
		if items[index], err = c.item(ctx, value, display.HTML, options); err != nil {
			return nil, err
		}
	}
	props["state"], props["items"] = nil, items

	return props, nil
}

// NormalizeColumnState displays native times in their own time zone.
func (c *TextColumn) NormalizeColumnState(state any) any {
	if value, ok := state.(time.Time); ok {
		return value.Format(time.DateTime)
	}

	return enums.Indirect(state)
}

// item styles the original value even when a format changes its text. A
// plain value is sent as it is.
func (c *TextColumn) item(ctx *filament.Context, value any, html bool, options []filament.SelectOption) (map[string]any, error) {
	ctx = c.ColumnValueContext(ctx, value)
	source, label := enums.Resolve(ctx, value, options)
	item := map[string]any{}
	if _, isTime := value.(time.Time); label == "" && !isTime && !c.formatting.NeedsFormatting() {
		item["state"] = value
	} else {
		formatted, err := c.formatting.FormatItem(ctx, value, html, label)
		if err != nil {
			return nil, err
		}
		item["state"] = formatted.Text
		for name, value := range map[string]any{
			"prefix": formatted.Prefix, "suffix": formatted.Suffix, "copyableState": formatted.CopyableState,
			"numberLocale": formatted.NumberLocale, "currency": formatted.Currency,
		} {
			if value != nil && value != "" {
				item[name] = value
			}
		}
	}

	color, icon, err := c.style.Resolve(ctx, source, "text column")
	if err != nil {
		return nil, err
	}
	iconColor, err := c.formatting.IconColor(ctx)
	if err != nil {
		return nil, err
	}
	tooltip, err := c.tooltip.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	for name, value := range map[string]string{"color": string(color), "icon": icon, "iconColor": string(iconColor), "tooltip": tooltip} {
		if strings.TrimSpace(value) != "" {
			item[name] = value
		}
	}

	return item, nil
}

// descriptionProp adds a description, left out when blank.
func descriptionProp(ctx *filament.Context, props map[string]any, name string, setting any) error {
	switch description := setting.(type) {
	case filament.Prop[string]:
		value, err := description.Resolve(ctx)
		if err != nil || strings.TrimSpace(value) == "" {
			return err
		}
		props[name] = value
	case filament.Prop[filament.HTMLString]:
		value, err := description.Resolve(ctx)
		if err != nil || strings.TrimSpace(string(value)) == "" {
			return err
		}
		props[name] = value
	}

	return nil
}

// normalizeText keeps the filled items of a list, or returns nil for a blank value.
func normalizeText(state any) any {
	list := reflect.ValueOf(state)
	if list.Kind() != reflect.Slice && list.Kind() != reflect.Array {
		if blankText(state) {
			return nil
		}

		return state
	}
	items := make([]any, 0, list.Len())
	for index := range list.Len() {
		if item := enums.Indirect(columnValue(list.Index(index).Interface())); !blankText(item) {
			items = append(items, item)
		}
	}
	if len(items) == 0 {
		return nil
	}

	return items
}

// columnValue reads through a pointer, such as a nullable attribute.
func columnValue(state any) any {
	value := reflect.Indirect(reflect.ValueOf(state))
	if !value.IsValid() {
		return nil
	}

	return value.Interface()
}

func blankText(value any) bool {
	if value == nil {
		return true
	}
	text := reflect.ValueOf(value)

	return text.Kind() == reflect.String && strings.TrimSpace(text.String()) == ""
}

// Package infolists provides read-only entries for page and form schemas.
package infolists

import (
	"cmp"
	"context"
	"encoding/json"
	"fmt"
	"math"
	"reflect"
	"regexp"
	"strconv"
	"strings"
	"time"

	"go.laravel.com/str"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// TextEntry displays a labeled value, or a list of values, as text without
// adding a form field. Without server formatting, the browser displays the
// state itself and can follow a state expression.
type TextEntry struct {
	filament.EntryBase[*TextEntry]

	formatState           func(ctx *filament.Context, state any) (any, error)
	timezone              filament.Prop[string]
	characterLimit        int
	characterLimitEnd     string
	wordLimit             int
	wordLimitEnd          string
	prefix                filament.Prop[string]
	suffix                filament.Prop[string]
	html                  filament.Prop[bool]
	markdown              filament.Prop[bool]
	prose                 filament.Prop[bool]
	color                 filament.Prop[filament.Color]
	icon                  filament.Prop[string]
	iconColor             filament.Prop[filament.Color]
	iconPosition          filament.Prop[filament.IconPosition]
	badge                 filament.Prop[bool]
	size                  filament.Prop[filament.TextSize]
	weight                filament.Prop[filament.FontWeight]
	fontFamily            filament.Prop[filament.FontFamily]
	lineClamp             filament.Prop[int]
	wrap                  filament.Prop[bool]
	copyable              filament.Prop[bool]
	copyableState         filament.Prop[string]
	copyMessage           filament.Prop[string]
	copyMessageDuration   filament.Prop[int]
	listWithLineBreaks    filament.Prop[bool]
	bulleted              filament.Prop[bool]
	listLimit             filament.Prop[int]
	expandableLimitedList filament.Prop[bool]
	separator             filament.Prop[string]
}

var _ filament.EntryStateNormalizer = (*TextEntry)(nil)

// NumberOption configures [TextEntry.Numeric].
type NumberOption interface {
	applyNumber(format *numberFormat)
}

// MoneyOption configures [TextEntry.Money].
type MoneyOption interface {
	applyMoney(format *moneyFormat)
}

type numberFormat struct {
	decimalPlaces      *int
	maxDecimalPlaces   *int
	decimalSeparator   *string
	thousandsSeparator *string
}

type moneyFormat struct {
	decimalPlaces *int
	divideBy      int
}

type numberOption func(format *numberFormat)

func (o numberOption) applyNumber(format *numberFormat) { o(format) }

type moneyOption func(format *moneyFormat)

func (o moneyOption) applyMoney(format *moneyFormat) { o(format) }

// DecimalPlacesOption is both a [NumberOption] and a [MoneyOption].
type DecimalPlacesOption int

func (o DecimalPlacesOption) applyNumber(format *numberFormat) {
	places := int(o)
	format.decimalPlaces = &places
}

func (o DecimalPlacesOption) applyMoney(format *moneyFormat) {
	places := int(o)
	format.decimalPlaces = &places
}

// DecimalPlaces shows exactly this many decimal places, in [TextEntry.Numeric] or [TextEntry.Money].
func DecimalPlaces(places int) DecimalPlacesOption { return DecimalPlacesOption(places) }

// MaxDecimalPlaces shows up to this many decimal places, without trailing
// zeros. It takes precedence over [DecimalPlaces].
func MaxDecimalPlaces(places int) NumberOption {
	return numberOption(func(format *numberFormat) { format.maxDecimalPlaces = &places })
}

// DecimalSeparator replaces the decimal point.
func DecimalSeparator(separator string) NumberOption {
	return numberOption(func(format *numberFormat) { format.decimalSeparator = &separator })
}

// ThousandsSeparator replaces the comma between thousands, or removes it when empty.
func ThousandsSeparator(separator string) NumberOption {
	return numberOption(func(format *numberFormat) { format.thousandsSeparator = &separator })
}

// DivideBy divides an amount before [TextEntry.Money] formats it, such as by
// 100 for cents. Zero leaves it unchanged.
func DivideBy(divisor int) MoneyOption {
	return moneyOption(func(format *moneyFormat) { format.divideBy = divisor })
}

// numericText matches the strings PHP's `is_numeric()` accepts in decimal notation.
var numericText = regexp.MustCompile(`^\s*[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?\s*$`)

// Layouts that dates read from text, besides RFC 3339.
var dateLayouts = []string{time.DateTime, time.DateOnly, time.RFC3339Nano}

// NewTextEntry returns a text entry whose name supplies the default label and lookup path.
func NewTextEntry(name string) *TextEntry {
	entry := &TextEntry{
		iconPosition: filament.NewProp[filament.IconPosition](filament.IconPositionBefore),
		wrap:         filament.NewProp[bool](true),
	}
	entry.EntryBase = filament.NewEntryBase(entry, name)

	return entry
}

// FormatStateUsing formats each value on the server. The callback receives
// the value itself, such as one item of a list, which [filament.Context.EntryState]
// also returns. Nil removes it, as do later calls to [TextEntry.Date],
// [TextEntry.Numeric] and the other formats, which replace it.
func (e *TextEntry) FormatStateUsing(format func(ctx *filament.Context, state any) (string, error)) *TextEntry {
	e.formatState = nil
	if format != nil {
		e.formatState = func(ctx *filament.Context, state any) (any, error) { return format(ctx, state) }
	}

	return e
}

// Date formats a time, a `2006-01-02 15:04:05`, date-only or RFC 3339 text,
// or a Unix timestamp in the entry's [TextEntry.Timezone], with an optional
// Go layout that defaults to `Jan 2, 2006`. Other values stay unchanged.
func (e *TextEntry) Date(layout ...string) *TextEntry {
	e.formatState = e.dateFormatter(layoutFormatter(layout, "Jan 2, 2006"))

	return e
}

// DateTime formats a date like [TextEntry.Date], with a layout that defaults to `Jan 2, 2006 15:04:05`.
func (e *TextEntry) DateTime(layout ...string) *TextEntry {
	e.formatState = e.dateFormatter(layoutFormatter(layout, "Jan 2, 2006 15:04:05"))

	return e
}

// Time formats a date like [TextEntry.Date], with a layout that defaults to `15:04:05`.
func (e *TextEntry) Time(layout ...string) *TextEntry {
	e.formatState = e.dateFormatter(layoutFormatter(layout, "15:04:05"))

	return e
}

// Since describes a date relative to now, such as `2 days ago`.
func (e *TextEntry) Since() *TextEntry {
	e.formatState = e.dateFormatter(formatSince)

	return e
}

// DateTooltip sets the tooltip to the date, formatted like [TextEntry.Date].
func (e *TextEntry) DateTooltip(layout ...string) *TextEntry {
	return e.dateTooltip(layoutFormatter(layout, "Jan 2, 2006"))
}

// DateTimeTooltip sets the tooltip to the date, formatted like [TextEntry.DateTime].
func (e *TextEntry) DateTimeTooltip(layout ...string) *TextEntry {
	return e.dateTooltip(layoutFormatter(layout, "Jan 2, 2006 15:04:05"))
}

// TimeTooltip sets the tooltip to the date, formatted like [TextEntry.Time].
func (e *TextEntry) TimeTooltip(layout ...string) *TextEntry {
	return e.dateTooltip(layoutFormatter(layout, "15:04:05"))
}

// SinceTooltip sets the tooltip to the date relative to now, like [TextEntry.Since].
func (e *TextEntry) SinceTooltip() *TextEntry {
	return e.dateTooltip(formatSince)
}

// Timezone sets the IANA time zone that dates display in, UTC by default.
func (e *TextEntry) Timezone[V string | func(ctx *filament.Context) (string, error)](timezone V) *TextEntry {
	e.timezone = filament.NewProp[string](timezone)

	return e
}

// Numeric formats a number, or numeric text, in English with commas between
// thousands. Without options, it shows up to three decimal places. Other
// values stay unchanged.
func (e *TextEntry) Numeric(options ...NumberOption) *TextEntry {
	var format numberFormat
	for _, option := range options {
		option.applyNumber(&format)
	}
	e.formatState = func(_ *filament.Context, state any) (any, error) {
		value, ok := numericValue(state)
		if !ok {
			return state, nil
		}

		return format.number(value), nil
	}

	return e
}

// Money formats a number as an amount of the ISO 4217 currency, USD when
// empty, in English, with the [DivideBy] and [DecimalPlaces] options. Other
// values stay unchanged.
func (e *TextEntry) Money(currency string, options ...MoneyOption) *TextEntry {
	var format moneyFormat
	for _, option := range options {
		option.applyMoney(&format)
	}
	currency = strings.ToUpper(cmp.Or(currency, "usd"))
	e.formatState = func(_ *filament.Context, state any) (any, error) {
		value, ok := numericValue(state)
		if !ok {
			return state, nil
		}
		if format.divideBy != 0 {
			value /= float64(format.divideBy)
		}

		return formatMoney(value, currency, format.decimalPlaces), nil
	}

	return e
}

// Limit shortens each value to length characters, adding end when it
// removes any. Zero removes the limit. HTML and Markdown are never shortened.
func (e *TextEntry) Limit(length int, end string) *TextEntry {
	e.characterLimit, e.characterLimitEnd = length, end

	return e
}

// Words shortens each value to count words, adding end when it removes
// any. Zero removes the limit. HTML and Markdown are never shortened.
func (e *TextEntry) Words(count int, end string) *TextEntry {
	e.wordLimit, e.wordLimitEnd = count, end

	return e
}

// Prefix sets text shown before each value. The callback runs for each value.
func (e *TextEntry) Prefix[V string | func(ctx *filament.Context) (string, error)](prefix V) *TextEntry {
	e.prefix = filament.NewProp[string](prefix)

	return e
}

// Suffix sets text shown after each value. The callback runs for each value.
func (e *TextEntry) Suffix[V string | func(ctx *filament.Context) (string, error)](suffix V) *TextEntry {
	e.suffix = filament.NewProp[string](suffix)

	return e
}

// PrefixActions replaces the components before the value, in the slot named prefixActions.
func (e *TextEntry) PrefixActions[V []filament.Component | func(ctx *filament.Context) ([]filament.Component, error)](actions V) *TextEntry {
	return e.Slot("prefixActions", actions)
}

// SuffixActions replaces the components after the value, in the slot named suffixActions.
func (e *TextEntry) SuffixActions[V []filament.Component | func(ctx *filament.Context) ([]filament.Component, error)](actions V) *TextEntry {
	return e.Slot("suffixActions", actions)
}

// HTML renders each value as HTML, which the browser sanitizes.
func (e *TextEntry) HTML[V bool | func(ctx *filament.Context) (bool, error)](html V) *TextEntry {
	e.html = filament.NewProp[bool](html)

	return e
}

// Markdown converts each value from Markdown in the browser, then renders it as sanitized HTML.
func (e *TextEntry) Markdown[V bool | func(ctx *filament.Context) (bool, error)](markdown V) *TextEntry {
	e.markdown = filament.NewProp[bool](markdown)

	return e
}

// Prose applies typography styles to rich content.
func (e *TextEntry) Prose[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](prose V) *TextEntry {
	e.prose = filament.NewProp[bool](prose)

	return e
}

// Color sets the text color. For a list, the callback runs for each item.
func (e *TextEntry) Color[V filament.Color | func(ctx *filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *TextEntry {
	e.color = filament.NewProp[filament.Color](color)

	return e
}

// Icon sets an icon beside the value. For a list, the callback runs for each item.
func (e *TextEntry) Icon[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](icon V) *TextEntry {
	e.icon = filament.NewProp[string](icon)

	return e
}

// IconColor sets the icon's color. For a list, the callback runs for each item.
func (e *TextEntry) IconColor[V filament.Color | func(ctx *filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *TextEntry {
	e.iconColor = filament.NewProp[filament.Color](color)

	return e
}

// IconPosition places the icon before the value, as by default, or after it.
func (e *TextEntry) IconPosition[V filament.IconPosition | func(ctx *filament.Context) (filament.IconPosition, error) | filament.Expression[filament.IconPosition]](position V) *TextEntry {
	e.iconPosition = filament.NewProp[filament.IconPosition](position)

	return e
}

// Badge displays each value as a badge.
func (e *TextEntry) Badge[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](badge V) *TextEntry {
	e.badge = filament.NewProp[bool](badge)

	return e
}

// Size sets the font size.
func (e *TextEntry) Size[V filament.TextSize | func(ctx *filament.Context) (filament.TextSize, error) | filament.Expression[filament.TextSize]](size V) *TextEntry {
	e.size = filament.NewProp[filament.TextSize](size)

	return e
}

// Weight sets the font weight.
func (e *TextEntry) Weight[V filament.FontWeight | func(ctx *filament.Context) (filament.FontWeight, error) | filament.Expression[filament.FontWeight]](weight V) *TextEntry {
	e.weight = filament.NewProp[filament.FontWeight](weight)

	return e
}

// FontFamily sets the font family.
func (e *TextEntry) FontFamily[V filament.FontFamily | func(ctx *filament.Context) (filament.FontFamily, error) | filament.Expression[filament.FontFamily]](family V) *TextEntry {
	e.fontFamily = filament.NewProp[filament.FontFamily](family)

	return e
}

// LineClamp truncates the text after this many lines. Zero removes the clamp.
func (e *TextEntry) LineClamp[V int | func(ctx *filament.Context) (int, error)](lines V) *TextEntry {
	e.lineClamp = filament.NewProp[int](lines)

	return e
}

// Wrap sets whether long text wraps, true by default.
func (e *TextEntry) Wrap[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](wrap V) *TextEntry {
	e.wrap = filament.NewProp[bool](wrap)

	return e
}

// Copyable lets the user copy each value to the clipboard.
func (e *TextEntry) Copyable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](copyable V) *TextEntry {
	e.copyable = filament.NewProp[bool](copyable)

	return e
}

// CopyableState sets the text copied instead of each displayed value. The
// callback runs for each value.
func (e *TextEntry) CopyableState[V string | func(ctx *filament.Context) (string, error)](state V) *TextEntry {
	e.copyableState = filament.NewProp[string](state)

	return e
}

// CopyMessage sets the message shown after copying, "Copied" by default. Blank text restores it.
func (e *TextEntry) CopyMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *TextEntry {
	e.copyMessage = filament.NewProp[string](message)

	return e
}

// CopyMessageDuration sets how many milliseconds the copy message shows, 2000 by default.
func (e *TextEntry) CopyMessageDuration[V int | func(ctx *filament.Context) (int, error)](milliseconds V) *TextEntry {
	e.copyMessageDuration = filament.NewProp[int](milliseconds)

	return e
}

// ListWithLineBreaks puts each item of a list on its own line.
func (e *TextEntry) ListWithLineBreaks[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](lineBreaks V) *TextEntry {
	e.listWithLineBreaks = filament.NewProp[bool](lineBreaks)

	return e
}

// Bulleted puts each item of a list on its own bulleted line.
func (e *TextEntry) Bulleted[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](bulleted V) *TextEntry {
	e.bulleted = filament.NewProp[bool](bulleted)

	return e
}

// LimitList shows only this many items of a list. Zero removes the limit.
func (e *TextEntry) LimitList[V int | func(ctx *filament.Context) (int, error)](limit V) *TextEntry {
	e.listLimit = filament.NewProp[int](limit)

	return e
}

// ExpandableLimitedList lets the user show the items [TextEntry.LimitList]
// hides, when each item has its own line.
func (e *TextEntry) ExpandableLimitedList[V bool | func(ctx *filament.Context) (bool, error)](expandable V) *TextEntry {
	e.expandableLimitedList = filament.NewProp[bool](expandable)

	return e
}

// Separator splits text state into a list, such as with ",". Empty text
// removes the separator.
func (e *TextEntry) Separator[V string | func(ctx *filament.Context) (string, error)](separator V) *TextEntry {
	e.separator = filament.NewProp[string](separator)

	return e
}

// Node returns the entry's type.
func (e *TextEntry) Node() filament.Node { return filament.Node{Type: "text-entry"} }

// LocalItemSupport allows text and expressions the browser can resolve.
func (e *TextEntry) LocalItemSupport() filament.LocalItemSupport {
	if e.HasEntryCallbacks() || !e.DisplaysStateInBrowser() || filament.HasCallbacks(
		e.html, e.markdown, e.prose, e.color, e.icon, e.iconColor, e.iconPosition, e.badge, e.size, e.weight,
		e.fontFamily, e.lineClamp, e.wrap, e.copyable, e.copyMessage, e.copyMessageDuration,
		e.listWithLineBreaks, e.bulleted, e.listLimit, e.expandableLimitedList,
	) {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{Component: e}
}

// DisplaysStateInBrowser reports whether the entry sends its state without
// formatting it on the server.
func (e *TextEntry) DisplaysStateInBrowser() bool {
	return e.formatState == nil && !isSet(e.separator) && e.characterLimit == 0 && e.wordLimit == 0 &&
		!isSet(e.prefix) && !isSet(e.suffix) && !isSet(e.copyableState)
}

// NormalizeEntryState splits text with the separator and accepts a list of
// scalars or times, leaving out blank items.
func (e *TextEntry) NormalizeEntryState(ctx *filament.Context, state any) (any, error) {
	if text, ok := state.(string); ok && isSet(e.separator) {
		separator, err := e.separator.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if separator != "" {
			parts := strings.Split(text, separator)
			items := make([]any, len(parts))
			for index, part := range parts {
				items[index] = part
			}
			state = items
		}
	}

	list := reflect.ValueOf(state)
	if list.Kind() != reflect.Slice && list.Kind() != reflect.Array {
		return e.normalizeItem(state)
	}
	items := make([]any, 0, list.Len())
	for index := range list.Len() {
		item, err := e.normalizeItem(list.Index(index).Interface())
		if err != nil {
			return nil, err
		}
		if item != nil {
			items = append(items, item)
		}
	}
	if len(items) == 0 {
		return nil, nil
	}

	return items, nil
}

// Render returns the entry with its state and presentation settings.
func (e *TextEntry) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := e.EntryProps(ctx)
	if err != nil {
		return filament.Node{}, err
	}
	if err := e.addValueProps(ctx, ctx.EntryState(), props); err != nil {
		return filament.Node{}, err
	}

	return filament.Node{Type: "text-entry", Props: props}, nil
}

type textEntryItem struct {
	Prefix        any    `json:"prefix"`
	Text          string `json:"text"`
	Suffix        any    `json:"suffix"`
	CopyableState any    `json:"copyableState"`
	Color         any    `json:"color"`
	Icon          any    `json:"icon"`
	IconColor     any    `json:"iconColor"`
	URL           any    `json:"url"`
	Tooltip       any    `json:"tooltip"`
}

// addValueProps adds the text settings, leaving out those at the browser's default.
func (e *TextEntry) addValueProps(ctx *filament.Context, state any, props map[string]any) error {
	list, isList := state.([]any)
	html, err := e.html.Resolve(ctx)
	if err != nil {
		return err
	}
	markdown, err := e.markdown.Resolve(ctx)
	if err != nil {
		return err
	}

	if isList {
		// Each item resolves its own link, tooltip, color and icon.
		props["tooltip"], props["url"] = nil, nil
	} else {
		if err := optionalColor(ctx, props, "color", e.color); err != nil {
			return err
		}
		if _, err := optional(ctx, props, "icon", e.icon, ""); err != nil {
			return err
		}
		if err := optionalColor(ctx, props, "iconColor", e.iconColor); err != nil {
			return err
		}
	}

	if err := choice(ctx, props, "iconPosition", e.iconPosition, filament.IconPositionBefore, "icon position", filament.IconPositionBefore, filament.IconPositionAfter); err != nil {
		return err
	}
	if _, err := optional(ctx, props, "badge", e.badge, false); err != nil {
		return err
	}
	if err := choice(ctx, props, "size", e.size, "", "text size", filament.TextSizeExtraSmall, filament.TextSizeSmall, filament.TextSizeMedium, filament.TextSizeLarge, filament.TextSizeExtraLarge); err != nil {
		return err
	}
	if err := choice(ctx, props, "weight", e.weight, "", "font weight", filament.FontWeightThin, filament.FontWeightExtraLight, filament.FontWeightLight, filament.FontWeightNormal, filament.FontWeightMedium, filament.FontWeightSemiBold, filament.FontWeightBold, filament.FontWeightExtraBold, filament.FontWeightBlack); err != nil {
		return err
	}
	if err := choice(ctx, props, "fontFamily", e.fontFamily, "", "font family", filament.FontFamilySans, filament.FontFamilySerif, filament.FontFamilyMono); err != nil {
		return err
	}
	lineClamp, err := positive(ctx, e.lineClamp, "line clamp")
	if err != nil {
		return err
	}
	props["lineClamp"] = filament.OptionalProp(lineClamp, e.lineClamp, 0)
	if _, err := optional(ctx, props, "wrap", e.wrap, true); err != nil {
		return err
	}
	if html || markdown {
		props["html"] = true
	}
	if markdown {
		props["markdown"] = true
	}
	if _, err := optional(ctx, props, "prose", e.prose, false); err != nil {
		return err
	}
	copyable, err := optional(ctx, props, "copyable", e.copyable, false)
	if err != nil {
		return err
	}
	// The message is only needed while copying can be on, including in the browser.
	if _, fixed := e.copyable.Value(); copyable || !fixed && !filament.HasCallbacks(e.copyable) {
		message := filament.OrIfBlank(e.copyMessage, "Copied")
		copyMessage, err := message.Resolve(ctx)
		if err != nil {
			return err
		}
		props["copyMessage"] = filament.ResolvedProp(copyMessage, message)
	}
	copyMessageDuration, err := positive(ctx, e.copyMessageDuration, "copy message duration")
	if err != nil {
		return err
	}
	props["copyMessageDuration"] = filament.OptionalProp(cmp.Or(copyMessageDuration, 2000), e.copyMessageDuration, 2000)

	lineBreaks, err := e.listWithLineBreaks.Resolve(ctx)
	if err != nil {
		return err
	}
	bulleted, err := e.bulleted.Resolve(ctx)
	if err != nil {
		return err
	}
	lineBreaks = lineBreaks || bulleted
	props["listWithLineBreaks"] = filament.OptionalProp(lineBreaks, e.listWithLineBreaks, false)
	props["bulleted"] = filament.OptionalProp(bulleted, e.bulleted, false)

	var limit, hidden int
	if isList {
		if limit, err = positive(ctx, e.listLimit, "list limit"); err != nil {
			return err
		}
		if limit > 0 {
			hidden = max(0, len(list)-limit)
		}
	}
	expandable := false
	if hidden > 0 && lineBreaks {
		if expandable, err = e.expandableLimitedList.Resolve(ctx); err != nil {
			return err
		}
	}
	if hidden > 0 && !expandable {
		list = list[:limit]
	}

	formatted := html || markdown
	switch _, isTime := state.(time.Time); {
	case state == nil:
	case isList:
		items := make([]textEntryItem, len(list))
		for index, value := range list {
			if items[index], err = e.listItem(ctx, value, formatted); err != nil {
				return err
			}
		}
		props["items"] = items
	case e.DisplaysStateInBrowser() && !isTime:
	default:
		// A single value takes its color, icon, link and tooltip from the
		// entry's props, which follow their expressions.
		item, err := e.formatItem(ctx, state, formatted)
		if err != nil {
			return err
		}
		props["items"] = []textEntryItem{item}
	}
	// Server-built items replace the state, which may hold text a formatter hides.
	if _, built := props["items"]; built {
		props["state"] = nil
	}

	switch {
	case expandable:
		props["limitList"] = limit
	case hidden > 0:
		props["moreListItemsCount"] = hidden
	}

	return nil
}

// listItem formats one item of a list, running callbacks with the item as the entry state.
func (e *TextEntry) listItem(ctx *filament.Context, value any, formatted bool) (textEntryItem, error) {
	ctx = e.EntryValueContext(ctx, value)
	item, err := e.formatItem(ctx, value, formatted)
	if err != nil {
		return item, err
	}
	color, err := e.color.Resolve(ctx)
	if err != nil {
		return item, err
	}
	icon, err := e.icon.Resolve(ctx)
	if err != nil {
		return item, err
	}
	iconColor, err := e.iconColor.Resolve(ctx)
	if err != nil {
		return item, err
	}
	for _, color := range []filament.Color{color, iconColor} {
		if err := validateColor(ctx, color); err != nil {
			return item, err
		}
	}

	return item, e.decorate(ctx, &item, color, icon, iconColor)
}

func (e *TextEntry) decorate(ctx *filament.Context, item *textEntryItem, color filament.Color, icon string, iconColor filament.Color) error {
	url, tooltip, err := e.EntryLink(ctx)
	if err != nil {
		return err
	}
	item.Color, item.Icon, item.IconColor = wire.TextOrNull(string(color)), wire.TextOrNull(icon), wire.TextOrNull(string(iconColor))
	item.URL, item.Tooltip = wire.TextOrNull(url), wire.TextOrNull(tooltip)

	return nil
}

func (e *TextEntry) formatItem(ctx *filament.Context, value any, formatted bool) (textEntryItem, error) {
	var item textEntryItem
	if e.formatState != nil {
		var err error
		if value, err = e.formatState(ctx.Clone(), value); err != nil {
			return item, err
		}
	}
	text, err := stringify(value)
	if err != nil {
		return item, err
	}

	if !formatted {
		if e.characterLimit > 0 {
			text = str.LimitWith(text, e.characterLimit, e.characterLimitEnd)
		}
		if e.wordLimit > 0 {
			text = str.WordsWith(text, e.wordLimit, e.wordLimitEnd)
		}
	}
	item.Text = text

	for _, setting := range []struct {
		prop   filament.Prop[string]
		target *any
	}{{e.prefix, &item.Prefix}, {e.suffix, &item.Suffix}, {e.copyableState, &item.CopyableState}} {
		resolved, err := setting.prop.Resolve(ctx)
		if err != nil {
			return item, err
		}
		*setting.target = wire.TextOrNull(resolved)
	}

	return item, nil
}

func (e *TextEntry) normalizeItem(state any) (any, error) {
	switch value := state.(type) {
	case nil, time.Time:
		return value, nil
	case json.Number:
		// Reject what the browser couldn't decode or hold, as for scalar entries.
		if number, err := value.Float64(); err == nil && json.Valid([]byte(value)) && !math.IsInf(number, 0) {
			return value, nil
		}

		return nil, fmt.Errorf("filament: text entry %q requires a valid number, got %q", e.EntryName(), value)
	}

	item := reflect.ValueOf(state)
	switch item.Kind() {
	case reflect.String:
		if strings.TrimSpace(item.String()) == "" {
			return nil, nil
		}

		return state, nil
	case reflect.Float32, reflect.Float64:
		if math.IsInf(item.Float(), 0) || math.IsNaN(item.Float()) {
			break
		}

		return state, nil
	case reflect.Bool, reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64,
		reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Uintptr:
		return state, nil
	}

	return nil, fmt.Errorf("filament: text entry %q requires text, a finite number, a bool, a time, a list of them or nil, got %T", e.EntryName(), state)
}

func (e *TextEntry) dateFormatter(format func(ctx context.Context, moment time.Time) string) func(ctx *filament.Context, state any) (any, error) {
	return func(ctx *filament.Context, state any) (any, error) {
		moment, ok := parseTime(state)
		if !ok {
			return state, nil
		}
		timezone, err := e.timezone.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		location, err := time.LoadLocation(cmp.Or(timezone, "UTC"))
		if err != nil {
			return nil, fmt.Errorf("filament: text entry %q timezone: %w", e.EntryName(), err)
		}

		return format(ctx, moment.In(location)), nil
	}
}

func (e *TextEntry) dateTooltip(format func(ctx context.Context, moment time.Time) string) *TextEntry {
	formatter := e.dateFormatter(format)

	return e.Tooltip(func(ctx *filament.Context) (string, error) {
		tooltip, err := formatter(ctx, ctx.EntryState())
		if err != nil {
			return "", err
		}

		return stringify(tooltip)
	})
}

func layoutFormatter(layout []string, fallback string) func(ctx context.Context, moment time.Time) string {
	if len(layout) > 1 {
		panic("filament: date formats take at most one layout")
	}
	if len(layout) == 1 {
		fallback = layout[0]
	}

	return func(_ context.Context, moment time.Time) string { return moment.Format(fallback) }
}

// parseTime reads a time, a Unix timestamp, or text in one of the date
// layouts, which is UTC unless it has an offset.
func parseTime(state any) (time.Time, bool) {
	switch value := state.(type) {
	case time.Time:
		return value, true
	case string:
		for _, layout := range dateLayouts {
			if moment, err := time.Parse(layout, value); err == nil {
				return moment, true
			}
		}

		return time.Time{}, false
	case json.Number:
		seconds, err := value.Int64()

		return time.Unix(seconds, 0), err == nil
	}

	timestamp := reflect.ValueOf(state)
	switch timestamp.Kind() {
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return time.Unix(timestamp.Int(), 0), true
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64:
		if timestamp.Uint() <= math.MaxInt64 {
			return time.Unix(int64(timestamp.Uint()), 0), true
		}
	}

	return time.Time{}, false
}

// numericValue reads a number or numeric text, but not a bool.
func numericValue(state any) (float64, bool) {
	switch value := state.(type) {
	case string:
		if !numericText.MatchString(value) {
			return 0, false
		}
		number, err := strconv.ParseFloat(strings.TrimSpace(value), 64)

		return number, err == nil
	case json.Number:
		number, err := value.Float64()

		return number, err == nil
	}

	number := reflect.ValueOf(state)
	switch number.Kind() {
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return float64(number.Int()), true
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Uintptr:
		return float64(number.Uint()), true
	case reflect.Float32, reflect.Float64:
		return number.Float(), true
	}

	return 0, false
}

// number formats value like PHP's `Number::format()` in English, which shows
// up to three decimal places unless told otherwise, rounding half to even.
func (f numberFormat) number(value float64) string {
	var text string
	switch {
	case f.maxDecimalPlaces != nil:
		text = formatNumber(value, 0, *f.maxDecimalPlaces)
	case f.decimalPlaces != nil:
		text = formatNumber(value, *f.decimalPlaces, *f.decimalPlaces)
	default:
		text = formatNumber(value, 0, 3)
	}

	if f.decimalSeparator == nil && f.thousandsSeparator == nil {
		return text
	}

	return strings.NewReplacer(",", valueOr(f.thousandsSeparator, ","), ".", valueOr(f.decimalSeparator, ".")).Replace(text)
}

func valueOr(value *string, fallback string) string {
	if value == nil {
		return fallback
	}

	return *value
}

// stringify returns the text of a value, as PHP casts it to a string.
func stringify(value any) (string, error) {
	switch value := value.(type) {
	case nil:
		return "", nil
	case string:
		return value, nil
	case bool:
		return strconv.FormatBool(value), nil
	case time.Time:
		return value.Format(time.DateTime), nil
	case json.Number:
		if !hasDecimalPart(value.String()) {
			return value.String(), nil
		}
		number, err := value.Float64()

		return formatFloat(number), err
	case fmt.Stringer:
		return value.String(), nil
	}

	scalar := reflect.ValueOf(value)
	switch scalar.Kind() {
	case reflect.String:
		return scalar.String(), nil
	case reflect.Bool:
		return strconv.FormatBool(scalar.Bool()), nil
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return strconv.FormatInt(scalar.Int(), 10), nil
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Uintptr:
		return strconv.FormatUint(scalar.Uint(), 10), nil
	case reflect.Float32, reflect.Float64:
		return formatFloat(scalar.Float()), nil
	}

	return "", fmt.Errorf("filament: a formatted entry value must be text, a number, a bool, a time or nil, got %T", value)
}

// optional resolves setting into props, left out at the browser's default.
func optional[T comparable](ctx *filament.Context, props map[string]any, name string, setting filament.Prop[T], fallback T) (T, error) {
	value, err := setting.Resolve(ctx)
	if err != nil {
		return value, err
	}
	props[name] = filament.OptionalProp(value, setting, fallback)

	return value, nil
}

func optionalColor(ctx *filament.Context, props map[string]any, name string, setting filament.Prop[filament.Color]) error {
	color, err := optional(ctx, props, name, setting, "")
	if err != nil {
		return err
	}

	return validateColor(ctx, color)
}

func validateColor(ctx *filament.Context, color filament.Color) error {
	if color == "" {
		return nil
	}
	_, err := filament.ColorProp(ctx, filament.NewProp[filament.Color](color), "text entry")

	return err
}

func choice[T ~string](ctx *filament.Context, props map[string]any, name string, setting filament.Prop[T], fallback T, description string, allowed ...T) error {
	prop, err := filament.OptionalChoiceProp(ctx, setting, fallback, description, allowed...)
	props[name] = prop

	return err
}

func positive(ctx *filament.Context, setting filament.Prop[int], description string) (int, error) {
	value, err := setting.Resolve(ctx)
	if err == nil && value < 0 {
		err = fmt.Errorf("filament: a %s cannot be negative, got %d", description, value)
	}

	return value, err
}

func isSet(setting filament.Prop[string]) bool {
	value, fixed := setting.Value()

	return !fixed || value != ""
}

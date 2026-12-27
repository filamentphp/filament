// Package infolists provides read-only entries for page and form schemas.
package infolists

import (
	"cmp"
	"encoding/json"
	"fmt"
	"math"
	"math/big"
	"reflect"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"go.laravel.com/str"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/enums"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/slots"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// TextEntry displays a labeled value, or a list of values, as text without
// adding a form field. Without server formatting, the browser displays the
// state itself and can follow a state expression.
type TextEntry struct {
	filament.EntryBase[*TextEntry]

	formatState           func(ctx *filament.Context, state any) (any, error)
	timezone              filament.Prop[string]
	dateFormats           dateFormats
	tooltipDateFormats    dateFormats
	numeric               numberFormat
	moneyDivideBy         filament.Prop[int]
	moneyLocale           filament.Prop[string]
	moneyDecimalPlaces    *filament.Prop[int]
	characterLimit        filament.Prop[int]
	characterLimitEnd     filament.Prop[string]
	wordLimit             filament.Prop[int]
	wordLimitEnd          filament.Prop[string]
	prefix                filament.Prop[string]
	suffix                filament.Prop[string]
	html                  filament.Prop[bool]
	markdown              filament.Prop[bool]
	prose                 filament.Prop[bool]
	style                 enums.Style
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
	listWithLineBreaks    filament.Prop[bool]
	bulleted              filament.Prop[bool]
	listLimit             filament.Prop[int]
	expandableLimitedList filament.Prop[bool]
	separator             filament.Prop[string]
}

var _ filament.EntryStateNormalizer = (*TextEntry)(nil)

// Only a formatter result opts into HTML. The same type in raw entry state is literal text.
type formattedHTML struct{ filament.HTMLString }

// numberFormat holds the settings [TextEntry.Numeric] reads. Nil leaves one unset.
type numberFormat struct {
	locale             filament.Prop[string]
	decimalPlaces      *filament.Prop[int]
	maxDecimalPlaces   *filament.Prop[int]
	decimalSeparator   *filament.Prop[string]
	thousandsSeparator *filament.Prop[string]
}

// dateKind selects a date format, or Since for a time relative to now.
type dateKind int

const (
	dateKindDate dateKind = iota
	dateKindDateTime
	dateKindTime
	dateKindSince
)

// dateFormats holds the layouts set for each date format. Empty uses the default.
type dateFormats struct {
	date, dateTime, time filament.Prop[string]
}

// layout returns the layout for kind, or false for a time relative to now.
func (f dateFormats) layout(ctx *filament.Context, kind dateKind) (string, bool, error) {
	setting, fallback := f.date, "Jan 2, 2006"
	switch kind {
	case dateKindDateTime:
		setting, fallback = f.dateTime, "Jan 2, 2006 15:04:05"
	case dateKindTime:
		setting, fallback = f.time, "15:04:05"
	case dateKindSince:
		return "", false, nil
	}
	layout, err := setting.Resolve(ctx)

	return cmp.Or(layout, fallback), true, err
}

// numericText matches the strings PHP's `is_numeric()` accepts in decimal notation.
var numericText = regexp.MustCompile(`^\s*[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?\s*$`)

// Layouts that dates read from text, besides RFC 3339.
var dateLayouts = []string{time.DateTime, time.DateOnly, time.RFC3339Nano}

// NewTextEntry returns a text entry whose name supplies the default label and lookup path.
func NewTextEntry(name string) *TextEntry {
	entry := &TextEntry{
		iconPosition:      filament.NewProp[filament.IconPosition](filament.IconPositionBefore),
		wrap:              filament.NewProp[bool](true),
		characterLimitEnd: filament.NewProp[string]("..."),
		wordLimitEnd:      filament.NewProp[string]("..."),
	}
	entry.EntryBase = filament.NewEntryBase(entry, name)

	return entry
}

// NewTextEntryFromAttribute returns a text entry named after the case, with its
// attribute's label.
func NewTextEntryFromAttribute(attributeCase filament.HasAttribute) *TextEntry {
	return filament.FromAttribute(attributeCase, NewTextEntry)
}

// FormatStateUsing formats each value on the server as text, an enum or [filament.HTMLString].
// The callback receives the value itself, such as one item of a list, which
// [filament.Context.EntryState] also returns. Each format replaces the last.
func (e *TextEntry) FormatStateUsing[T filament.SelectOptionKey](format func(ctx *filament.Context, state any) (T, error)) *TextEntry {
	if format == nil {
		return e.WithoutFormatStateUsing()
	}
	e.formatState = func(ctx *filament.Context, state any) (any, error) {
		result, err := format(ctx, state)
		if html, ok := any(result).(filament.HTMLString); ok {
			return formattedHTML{html}, err
		}

		return result, err
	}

	return e
}

// WithoutFormatStateUsing removes the current format, including a date or number format.
func (e *TextEntry) WithoutFormatStateUsing() *TextEntry {
	e.formatState = nil

	return e
}

// Date formats a time, a `2006-01-02 15:04:05`, date-only or RFC 3339 text,
// or a Unix timestamp in the entry's [TextEntry.Timezone], by default with
// the layout `Jan 2, 2006`. Other values stay unchanged.
func (e *TextEntry) Date() *TextEntry {
	e.formatState = e.dateFormatter(&e.dateFormats, dateKindDate)

	return e
}

// DateFormat sets the Go layout for [TextEntry.Date].
func (e *TextEntry) DateFormat[V string | func(ctx *filament.Context) (string, error)](layout V) *TextEntry {
	e.dateFormats.date = filament.NewProp[string](layout)

	return e
}

// DateTime formats a date like [TextEntry.Date], by default with the layout `Jan 2, 2006 15:04:05`.
func (e *TextEntry) DateTime() *TextEntry {
	e.formatState = e.dateFormatter(&e.dateFormats, dateKindDateTime)

	return e
}

// DateTimeFormat sets the Go layout for [TextEntry.DateTime].
func (e *TextEntry) DateTimeFormat[V string | func(ctx *filament.Context) (string, error)](layout V) *TextEntry {
	e.dateFormats.dateTime = filament.NewProp[string](layout)

	return e
}

// Time formats a date like [TextEntry.Date], by default with the layout `15:04:05`.
func (e *TextEntry) Time() *TextEntry {
	e.formatState = e.dateFormatter(&e.dateFormats, dateKindTime)

	return e
}

// TimeFormat sets the Go layout for [TextEntry.Time].
func (e *TextEntry) TimeFormat[V string | func(ctx *filament.Context) (string, error)](layout V) *TextEntry {
	e.dateFormats.time = filament.NewProp[string](layout)

	return e
}

// Since describes a date relative to now, such as `2 days ago`.
func (e *TextEntry) Since() *TextEntry {
	e.formatState = e.dateFormatter(&e.dateFormats, dateKindSince)

	return e
}

// DateTooltip sets the tooltip to the date, formatted like [TextEntry.Date].
func (e *TextEntry) DateTooltip() *TextEntry {
	return e.dateTooltip(dateKindDate)
}

// DateTooltipFormat sets the Go layout for [TextEntry.DateTooltip].
func (e *TextEntry) DateTooltipFormat[V string | func(ctx *filament.Context) (string, error)](layout V) *TextEntry {
	e.tooltipDateFormats.date = filament.NewProp[string](layout)

	return e
}

// DateTimeTooltip sets the tooltip to the date, formatted like [TextEntry.DateTime].
func (e *TextEntry) DateTimeTooltip() *TextEntry {
	return e.dateTooltip(dateKindDateTime)
}

// DateTimeTooltipFormat sets the Go layout for [TextEntry.DateTimeTooltip].
func (e *TextEntry) DateTimeTooltipFormat[V string | func(ctx *filament.Context) (string, error)](layout V) *TextEntry {
	e.tooltipDateFormats.dateTime = filament.NewProp[string](layout)

	return e
}

// TimeTooltip sets the tooltip to the date, formatted like [TextEntry.Time].
func (e *TextEntry) TimeTooltip() *TextEntry {
	return e.dateTooltip(dateKindTime)
}

// TimeTooltipFormat sets the Go layout for [TextEntry.TimeTooltip].
func (e *TextEntry) TimeTooltipFormat[V string | func(ctx *filament.Context) (string, error)](layout V) *TextEntry {
	e.tooltipDateFormats.time = filament.NewProp[string](layout)

	return e
}

// SinceTooltip sets the tooltip to the date relative to now, like [TextEntry.Since].
func (e *TextEntry) SinceTooltip() *TextEntry {
	return e.dateTooltip(dateKindSince)
}

// Timezone sets the IANA time zone that dates and date tooltips display in, UTC by default.
func (e *TextEntry) Timezone[V string | func(ctx *filament.Context) (string, error)](timezone V) *TextEntry {
	e.timezone = filament.NewProp[string](timezone)

	return e
}

// Numeric formats a number, or numeric text, in English with commas between
// thousands and up to three decimal places. Other values stay unchanged.
func (e *TextEntry) Numeric() *TextEntry {
	e.formatState = func(ctx *filament.Context, state any) (any, error) {
		value, ok := numericValue(state)
		if !ok {
			return state, nil
		}

		return e.numeric.number(ctx, value)
	}

	return e
}

// NumericDecimalPlaces shows exactly this many decimal places in [TextEntry.Numeric].
func (e *TextEntry) NumericDecimalPlaces[V int | func(ctx *filament.Context) (int, error)](places V) *TextEntry {
	e.numeric.decimalPlaces = new(filament.NewProp[int](places))

	return e
}

// NumericLocale sets the locale for [TextEntry.Numeric] unless custom separators are set.
func (e *TextEntry) NumericLocale[V string | func(ctx *filament.Context) (string, error)](locale V) *TextEntry {
	e.numeric.locale = filament.NewProp[string](locale)

	return e
}

// WithoutNumericLocale restores English number formatting.
func (e *TextEntry) WithoutNumericLocale() *TextEntry {
	return e.NumericLocale("")
}

// NumericDecimalSeparator replaces the decimal point in [TextEntry.Numeric].
func (e *TextEntry) NumericDecimalSeparator[V string | func(ctx *filament.Context) (string, error)](separator V) *TextEntry {
	e.numeric.decimalSeparator = new(filament.NewProp[string](separator))

	return e
}

// WithoutNumericDecimalSeparator clears the custom decimal separator.
func (e *TextEntry) WithoutNumericDecimalSeparator() *TextEntry {
	e.numeric.decimalSeparator = nil

	return e
}

// NumericThousandsSeparator replaces the comma between thousands in
// [TextEntry.Numeric]. Empty text removes it.
func (e *TextEntry) NumericThousandsSeparator[V string | func(ctx *filament.Context) (string, error)](separator V) *TextEntry {
	e.numeric.thousandsSeparator = new(filament.NewProp[string](separator))

	return e
}

// WithoutNumericThousandsSeparator clears the custom thousands separator.
func (e *TextEntry) WithoutNumericThousandsSeparator() *TextEntry {
	e.numeric.thousandsSeparator = nil

	return e
}

// NumericMaxDecimalPlaces shows up to this many decimal places in
// [TextEntry.Numeric], without trailing zeros. It takes precedence over
// [TextEntry.NumericDecimalPlaces].
func (e *TextEntry) NumericMaxDecimalPlaces[V int | func(ctx *filament.Context) (int, error)](places V) *TextEntry {
	e.numeric.maxDecimalPlaces = new(filament.NewProp[int](places))

	return e
}

// Money formats a number as an amount of the ISO 4217 currency, USD when
// empty, in English with the currency's decimal places. Other values stay
// unchanged.
func (e *TextEntry) Money[V string | func(ctx *filament.Context) (string, error)](currency V) *TextEntry {
	setting := filament.NewProp[string](currency)
	e.formatState = func(ctx *filament.Context, state any) (any, error) {
		value, ok := numericValue(state)
		if !ok {
			return state, nil
		}
		currency, err := setting.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		divideBy, err := e.moneyDivideBy.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if divideBy != 0 {
			value.Quo(value, big.NewRat(int64(divideBy), 1))
		}
		decimalPlaces, err := resolveSet(ctx, e.moneyDecimalPlaces)
		if err != nil {
			return nil, err
		}
		locale, err := e.moneyLocale.Resolve(ctx)
		if err != nil {
			return nil, err
		}

		return formatMoney(value, strings.ToUpper(cmp.Or(currency, "usd")), decimalPlaces, locale), nil
	}

	return e
}

// MoneyDivideBy divides an amount before [TextEntry.Money] formats it, such
// as by 100 for cents. Zero leaves it unchanged.
func (e *TextEntry) MoneyDivideBy[V int | func(ctx *filament.Context) (int, error)](divisor V) *TextEntry {
	e.moneyDivideBy = filament.NewProp[int](divisor)

	return e
}

// MoneyLocale sets the locale for [TextEntry.Money].
func (e *TextEntry) MoneyLocale[V string | func(ctx *filament.Context) (string, error)](locale V) *TextEntry {
	e.moneyLocale = filament.NewProp[string](locale)

	return e
}

// WithoutMoneyLocale restores English money formatting.
func (e *TextEntry) WithoutMoneyLocale() *TextEntry {
	return e.MoneyLocale("")
}

// MoneyDecimalPlaces shows this many decimal places in [TextEntry.Money]
// instead of the currency's.
func (e *TextEntry) MoneyDecimalPlaces[V int | func(ctx *filament.Context) (int, error)](places V) *TextEntry {
	e.moneyDecimalPlaces = new(filament.NewProp[int](places))

	return e
}

// Limit shortens each value to length characters, adding [TextEntry.LimitEnd]
// when it removes any. Zero removes the limit. HTML and Markdown are never shortened.
func (e *TextEntry) Limit[V int | func(ctx *filament.Context) (int, error)](length V) *TextEntry {
	e.characterLimit = filament.NewProp[int](length)

	return e
}

// LimitEnd sets the text [TextEntry.Limit] adds, `...` by default.
func (e *TextEntry) LimitEnd[V string | func(ctx *filament.Context) (string, error)](end V) *TextEntry {
	e.characterLimitEnd = filament.NewProp[string](end)

	return e
}

// Words shortens each value to count words, adding [TextEntry.WordsEnd] when
// it removes any. Zero removes the limit. HTML and Markdown are never shortened.
func (e *TextEntry) Words[V int | func(ctx *filament.Context) (int, error)](count V) *TextEntry {
	e.wordLimit = filament.NewProp[int](count)

	return e
}

// WordsEnd sets the text [TextEntry.Words] adds, `...` by default.
func (e *TextEntry) WordsEnd[V string | func(ctx *filament.Context) (string, error)](end V) *TextEntry {
	e.wordLimitEnd = filament.NewProp[string](end)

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

// PrefixAction adds an action before the value.
func (e *TextEntry) PrefixAction(action filament.Component) *TextEntry {
	return e.PrefixActions([]filament.Component{action})
}

// PrefixActions adds actions before the value in registration order.
func (e *TextEntry) PrefixActions[V []filament.Component | func(ctx *filament.Context) ([]filament.Component, error)](actions V) *TextEntry {
	e.addAffixActions("prefixActions", actions)

	return e
}

// SuffixAction adds an action after the value.
func (e *TextEntry) SuffixAction(action filament.Component) *TextEntry {
	return e.SuffixActions([]filament.Component{action})
}

// SuffixActions adds actions after the value in registration order.
func (e *TextEntry) SuffixActions[V []filament.Component | func(ctx *filament.Context) ([]filament.Component, error)](actions V) *TextEntry {
	e.addAffixActions("suffixActions", actions)

	return e
}

func (e *TextEntry) addAffixActions[V []filament.Component | func(ctx *filament.Context) ([]filament.Component, error)](name string, actions V) {
	setting := filament.NewProp[[]filament.Component](actions)
	if fixed, ok := setting.Value(); ok {
		setting = filament.NewProp[[]filament.Component](slices.Clone(fixed))
	}
	if !slots.AppendEntryActions(e, name, setting) {
		e.Slot(name, actions)
	}
	slots.SmallTriggers(e, name)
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
	e.style.Color, e.style.WithoutColor = filament.NewProp[filament.Color](color), false

	return e
}

// WithoutColor suppresses the enum's color.
func (e *TextEntry) WithoutColor() *TextEntry {
	e.style.Color, e.style.WithoutColor = filament.Prop[filament.Color]{}, true

	return e
}

// Icon sets an icon beside the value. For a list, the callback runs for each item.
func (e *TextEntry) Icon[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](icon V) *TextEntry {
	e.style.Icon, e.style.WithoutIcon = filament.NewProp[string](icon), false

	return e
}

// WithoutIcon suppresses the enum's icon.
func (e *TextEntry) WithoutIcon() *TextEntry {
	e.style.Icon, e.style.WithoutIcon = filament.Prop[string]{}, true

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
		e.html, e.markdown, e.prose, e.style.Color, e.style.Icon, e.iconColor, e.iconPosition, e.badge, e.size, e.weight,
		e.fontFamily, e.lineClamp, e.wrap, e.copyable, e.copyMessage,
		e.listWithLineBreaks, e.bulleted, e.listLimit, e.expandableLimitedList,
	) {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{Component: e}
}

// DisplaysStateInBrowser reports whether the entry sends its state without
// formatting it on the server.
func (e *TextEntry) DisplaysStateInBrowser() bool {
	return e.formatState == nil && !isSet(e.separator) && !isPositive(e.characterLimit) && !isPositive(e.wordLimit) &&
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
	Text          any    `json:"text"`
	NumberLocale  string `json:"numberLocale,omitempty"`
	Currency      string `json:"currency,omitempty"`
	Suffix        any    `json:"suffix"`
	CopyableState any    `json:"copyableState"`
	Color         any    `json:"color"`
	Icon          any    `json:"icon"`
	IconColor     any    `json:"iconColor"`
	URL           any    `json:"url"`
	Tooltip       any    `json:"tooltip"`
}

func enumFallback[T ~string](setting filament.Prop[T], fallback func() T) (filament.Prop[T], error) {
	expression, ok := fields.PropExpression(setting).(filament.Expression[T])
	if !ok {
		return setting, nil
	}
	err := fields.MapExpressionResults(&expression, func(result any) (any, error) {
		if result.(T) == "" {
			return fallback(), nil
		}

		return result, nil
	})

	return filament.NewProp[T](expression), err
}

// addValueProps adds the text settings, leaving out those at the browser's default.
func (e *TextEntry) addValueProps(ctx *filament.Context, state any, props map[string]any) error {
	list, isList := state.([]any)
	var options []filament.SelectOption
	if attribute := e.AttributeCase(); attribute != nil {
		options = fields.DisplayOptions(attribute.Attribute(), ctx.SubjectType()).([]filament.SelectOption)
		// The browser can't format a newly selected enum from its stored key.
		if state == nil && slices.ContainsFunc(options, enums.IsOption) {
			props["state"] = nil
		}
	}
	value, label := enums.Resolve(ctx, state, options)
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
		style := e.style
		if source, ok := value.(filament.HasColor); ok {
			if style.Color, err = enumFallback(style.Color, source.Color); err != nil {
				return err
			}
		}
		if source, ok := value.(filament.HasIcon); ok {
			if style.Icon, err = enumFallback(style.Icon, source.Icon); err != nil {
				return err
			}
		}
		color, icon, err := style.Resolve(ctx, value, "text entry")
		if err != nil {
			return err
		}
		props["color"] = filament.OptionalProp(color, style.Color, "")
		props["icon"] = filament.OptionalProp(icon, style.Icon, "")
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
		message := filament.OrIfBlank(e.copyMessage, localization.Get(ctx, "filament::components/copyable.messages.copied"))
		copyMessage, err := message.Resolve(ctx)
		if err != nil {
			return err
		}
		props["copyMessage"] = filament.ResolvedProp(copyMessage, message)
	}

	lineBreaks, err := e.listWithLineBreaks.Resolve(ctx)
	if err != nil {
		return err
	}
	bulleted, err := e.bulleted.Resolve(ctx)
	if err != nil {
		return err
	}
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
	_, fixedLines := e.listWithLineBreaks.Value()
	_, fixedBullets := e.bulleted.Value()
	canBreakLines := lineBreaks || bulleted || (!fixedLines && !filament.HasCallbacks(e.listWithLineBreaks)) || (!fixedBullets && !filament.HasCallbacks(e.bulleted))
	if hidden > 0 && canBreakLines {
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
			if items[index], err = e.listItem(ctx, value, formatted, options); err != nil {
				return err
			}
		}
		props["items"] = items
	case label == "" && e.DisplaysStateInBrowser() && !isTime:
	default:
		// A single value takes its color, icon, link and tooltip from the
		// entry's props, which follow their expressions.
		item, err := e.formatItem(ctx, state, formatted, label)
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
func (e *TextEntry) listItem(ctx *filament.Context, value any, formatted bool, options []filament.SelectOption) (textEntryItem, error) {
	ctx = e.EntryValueContext(ctx, value)
	source, label := enums.Resolve(ctx, value, options)
	item, err := e.formatItem(ctx, value, formatted, label)
	if err != nil {
		return item, err
	}
	color, icon, err := e.style.Resolve(ctx, source, "text entry")
	if err != nil {
		return item, err
	}
	iconColor, err := e.iconColor.Resolve(ctx)
	if err != nil {
		return item, err
	}
	if err := validateColor(ctx, iconColor); err != nil {
		return item, err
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

func (e *TextEntry) formatItem(ctx *filament.Context, value any, formatted bool, label string) (textEntryItem, error) {
	var item textEntryItem
	if e.formatState != nil {
		var err error
		if value, err = e.formatState(ctx.Clone(), value); err != nil {
			return item, err
		}
		_, label = enums.Resolve(ctx, value, nil)
	}
	if label != "" {
		value = label
	}
	if html, ok := value.(formattedHTML); ok {
		item.Text = html.HTMLString
	} else {
		number, localized := value.(localizedNumber)
		if localized {
			value = number.digits
		}
		text, err := stringify(value)
		if err != nil {
			return item, err
		}
		if !formatted {
			text, err = e.shorten(ctx, text)
			if err != nil {
				return item, err
			}
		}
		item.Text = text
		if localized && text == number.digits {
			item.NumberLocale, item.Currency = number.locale, number.currency
		}
	}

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

func (e *TextEntry) shorten(ctx *filament.Context, text string) (string, error) {
	for _, limit := range []struct {
		count   filament.Prop[int]
		end     filament.Prop[string]
		shorten func(text string, count int, end string) string
	}{{e.characterLimit, e.characterLimitEnd, str.LimitWith}, {e.wordLimit, e.wordLimitEnd, str.WordsWith}} {
		count, err := limit.count.Resolve(ctx)
		if err != nil {
			return "", err
		}
		if count <= 0 {
			continue
		}
		end, err := limit.end.Resolve(ctx)
		if err != nil {
			return "", err
		}
		text = limit.shorten(text, count, end)
	}

	return text, nil
}

func (e *TextEntry) normalizeItem(state any) (any, error) {
	state = enums.Indirect(state)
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

func (e *TextEntry) dateFormatter(formats *dateFormats, kind dateKind) func(ctx *filament.Context, state any) (any, error) {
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
		layout, hasLayout, err := formats.layout(ctx, kind)
		if err != nil {
			return nil, err
		}
		if !hasLayout {
			return formatSince(ctx, moment.In(location)), nil
		}

		return moment.In(location).Format(layout), nil
	}
}

func (e *TextEntry) dateTooltip(kind dateKind) *TextEntry {
	formatter := e.dateFormatter(&e.tooltipDateFormats, kind)

	return e.Tooltip(func(ctx *filament.Context) (string, error) {
		tooltip, err := formatter(ctx, ctx.EntryState())
		if err != nil {
			return "", err
		}

		return stringify(tooltip)
	})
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

// Keep integer and decimal digits exact, using the shortest decimal form of floats.
func numericValue(state any) (*big.Rat, bool) {
	number := reflect.ValueOf(state)
	switch number.Kind() {
	case reflect.String:
		text := strings.TrimSpace(number.String())
		if !numericText.MatchString(text) {
			return nil, false
		}
		if _, err := strconv.ParseFloat(text, 64); err != nil {
			return nil, false
		}

		return new(big.Rat).SetString(text)
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return new(big.Rat).SetInt64(number.Int()), true
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Uintptr:
		return new(big.Rat).SetUint64(number.Uint()), true
	case reflect.Float32, reflect.Float64:
		return new(big.Rat).SetString(strconv.FormatFloat(number.Float(), 'f', -1, number.Type().Bits()))
	}

	return nil, false
}

func (f numberFormat) number(ctx *filament.Context, value *big.Rat) (any, error) {
	maxDecimalPlaces, err := resolveSet(ctx, f.maxDecimalPlaces)
	if err != nil {
		return "", err
	}
	decimalPlaces, err := resolveSet(ctx, f.decimalPlaces)
	if err != nil {
		return "", err
	}
	decimalSeparator, err := resolveSet(ctx, f.decimalSeparator)
	if err != nil {
		return "", err
	}
	thousandsSeparator, err := resolveSet(ctx, f.thousandsSeparator)
	if err != nil {
		return "", err
	}

	minimum, maximum := 0, 3
	switch {
	case maxDecimalPlaces != nil:
		maximum = *maxDecimalPlaces
	case decimalPlaces != nil:
		minimum, maximum = *decimalPlaces, *decimalPlaces
	}

	if decimalSeparator == nil && thousandsSeparator == nil {
		locale, err := f.locale.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		text := formatNumber(value, minimum, maximum, locale == "")
		if locale != "" {
			return localizedNumber{digits: text, locale: locale}, nil
		}

		return text, nil
	}
	text := formatNumber(value, minimum, maximum, true)

	return strings.NewReplacer(",", valueOr(thousandsSeparator, ","), ".", valueOr(decimalSeparator, ".")).Replace(text), nil
}

// resolveSet resolves a setting that may be unset, returning nil when it is.
func resolveSet[T any](ctx *filament.Context, setting *filament.Prop[T]) (*T, error) {
	if setting == nil {
		return nil, nil
	}
	value, err := setting.Resolve(ctx)

	return &value, err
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

func isPositive(setting filament.Prop[int]) bool {
	value, fixed := setting.Value()

	return !fixed || value > 0
}

func isSet(setting filament.Prop[string]) bool {
	value, fixed := setting.Value()

	return !fixed || value != ""
}

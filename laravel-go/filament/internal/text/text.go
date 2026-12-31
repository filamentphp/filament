// Package text holds the formatting that text entries and text columns share.
package text

import (
	"cmp"
	"fmt"
	"slices"
	"strings"
	"time"

	"go.laravel.com/str"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/dates"
	"github.com/filamentphp/filament-laravel-go/internal/enums"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/numbers"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Options connect the shared settings to the component that embeds them.
type Options struct {
	// Component names the component in errors, such as `text entry "name"`.
	Component string
	// Kind names the kind of component in color errors, such as "text entry".
	Kind string
	// FollowsExpressions sends settings with their expressions for the
	// browser to follow, instead of only their resolved values.
	FollowsExpressions bool
	// State returns the current value in a presentation callback.
	State func(ctx *filament.Context) any
	// Tooltip sets the component's tooltip for the date tooltip shortcuts.
	Tooltip func(tooltip func(ctx *filament.Context) (string, error))
}

// Settings holds the shared formatting settings of one component.
type Settings struct {
	options Options

	format                func(ctx *filament.Context, state any) (any, error)
	timezone              filament.Prop[string]
	dateFormats           dates.Formats
	tooltipDateFormats    dates.Formats
	numeric               numbers.Numeric[*filament.Context]
	money                 numbers.Money[*filament.Context]
	characterLimit        filament.Prop[int]
	characterLimitEnd     filament.Prop[string]
	wordLimit             filament.Prop[int]
	wordLimitEnd          filament.Prop[string]
	prefix                filament.Prop[string]
	suffix                filament.Prop[string]
	html                  filament.Prop[bool]
	markdown              filament.Prop[bool]
	iconColor             filament.Prop[filament.Color]
	iconPosition          filament.Prop[filament.IconPosition]
	badge                 filament.Prop[bool]
	size                  filament.Prop[filament.TextSize]
	weight                filament.Prop[filament.FontWeight]
	fontFamily            filament.Prop[filament.FontFamily]
	lineClamp             filament.Prop[int]
	copyable              filament.Prop[bool]
	copyableState         filament.Prop[string]
	copyMessage           filament.Prop[string]
	bulleted              filament.Prop[bool]
	listLimit             filament.Prop[int]
	expandableLimitedList filament.Prop[bool]
	separator             filament.Prop[string]
}

// Formatting adds the shared formatting setters to the component that embeds
// it. The component reads the settings through the [Settings] [New] returns.
type Formatting[Self any] struct {
	owner    Self
	settings *Settings
}

// HTML marks text that a formatter returned as HTML. Raw state is literal text.
type HTML struct{ filament.HTMLString }

// New returns the setters for owner and the settings they change.
func New[Self any](owner Self, options Options) (Formatting[Self], *Settings) {
	settings := &Settings{
		options:           options,
		iconPosition:      filament.NewProp[filament.IconPosition](filament.IconPositionBefore),
		characterLimitEnd: filament.NewProp[string]("..."),
		wordLimitEnd:      filament.NewProp[string]("..."),
	}

	return Formatting[Self]{owner: owner, settings: settings}, settings
}

// Date formats a time, a `2006-01-02 15:04:05`, date-only or RFC 3339 text,
// or a Unix timestamp in the Timezone, by default with the
// layout `Jan 2, 2006`. Other values stay unchanged.
func (f *Formatting[Self]) Date() Self {
	f.settings.format = f.settings.dateFormatter(&f.settings.dateFormats, dates.Date)

	return f.owner
}

// DateFormat sets the Go layout for Date.
func (f *Formatting[Self]) DateFormat[V string | func(ctx *filament.Context) (string, error)](layout V) Self {
	f.settings.dateFormats.Date = filament.NewProp[string](layout)

	return f.owner
}

// DateTime formats a date like Date, by default with the layout `Jan 2, 2006 15:04:05`.
func (f *Formatting[Self]) DateTime() Self {
	f.settings.format = f.settings.dateFormatter(&f.settings.dateFormats, dates.DateTime)

	return f.owner
}

// DateTimeFormat sets the Go layout for DateTime.
func (f *Formatting[Self]) DateTimeFormat[V string | func(ctx *filament.Context) (string, error)](layout V) Self {
	f.settings.dateFormats.DateTime = filament.NewProp[string](layout)

	return f.owner
}

// Time formats a date like Date, by default with the layout `15:04:05`.
func (f *Formatting[Self]) Time() Self {
	f.settings.format = f.settings.dateFormatter(&f.settings.dateFormats, dates.Time)

	return f.owner
}

// TimeFormat sets the Go layout for Time.
func (f *Formatting[Self]) TimeFormat[V string | func(ctx *filament.Context) (string, error)](layout V) Self {
	f.settings.dateFormats.Time = filament.NewProp[string](layout)

	return f.owner
}

// Since describes a date relative to now, such as `2 days ago`.
func (f *Formatting[Self]) Since() Self {
	f.settings.format = f.settings.dateFormatter(&f.settings.dateFormats, dates.Since)

	return f.owner
}

// DateTooltip sets the tooltip to the date, formatted like Date. A later
// Tooltip call replaces it, and Tooltip("") removes it, as for every date tooltip.
func (f *Formatting[Self]) DateTooltip() Self {
	return f.dateTooltip(dates.Date)
}

// DateTooltipFormat sets the Go layout for DateTooltip.
func (f *Formatting[Self]) DateTooltipFormat[V string | func(ctx *filament.Context) (string, error)](layout V) Self {
	f.settings.tooltipDateFormats.Date = filament.NewProp[string](layout)

	return f.owner
}

// DateTimeTooltip sets the tooltip to the date, formatted like DateTime.
func (f *Formatting[Self]) DateTimeTooltip() Self {
	return f.dateTooltip(dates.DateTime)
}

// DateTimeTooltipFormat sets the Go layout for DateTimeTooltip.
func (f *Formatting[Self]) DateTimeTooltipFormat[V string | func(ctx *filament.Context) (string, error)](layout V) Self {
	f.settings.tooltipDateFormats.DateTime = filament.NewProp[string](layout)

	return f.owner
}

// TimeTooltip sets the tooltip to the date, formatted like Time.
func (f *Formatting[Self]) TimeTooltip() Self {
	return f.dateTooltip(dates.Time)
}

// TimeTooltipFormat sets the Go layout for TimeTooltip.
func (f *Formatting[Self]) TimeTooltipFormat[V string | func(ctx *filament.Context) (string, error)](layout V) Self {
	f.settings.tooltipDateFormats.Time = filament.NewProp[string](layout)

	return f.owner
}

// SinceTooltip sets the tooltip to the date relative to now, like Since.
func (f *Formatting[Self]) SinceTooltip() Self {
	return f.dateTooltip(dates.Since)
}

// Timezone sets the IANA time zone that dates and date tooltips display in, UTC by default.
func (f *Formatting[Self]) Timezone[V string | func(ctx *filament.Context) (string, error)](timezone V) Self {
	f.settings.timezone = filament.NewProp[string](timezone)

	return f.owner
}

// Numeric formats a number, or numeric text, in English with commas between
// thousands and up to three decimal places. Other values stay unchanged.
func (f *Formatting[Self]) Numeric() Self {
	settings := f.settings
	settings.format = func(ctx *filament.Context, state any) (any, error) { return settings.numeric.Format(ctx, state) }

	return f.owner
}

// NumericDecimalPlaces shows exactly this many decimal places in Numeric.
func (f *Formatting[Self]) NumericDecimalPlaces[V int | func(ctx *filament.Context) (int, error)](places V) Self {
	f.settings.numeric.DecimalPlaces = filament.NewProp[int](places)

	return f.owner
}

// NumericLocale sets the locale for Numeric unless custom separators are set.
func (f *Formatting[Self]) NumericLocale[V string | func(ctx *filament.Context) (string, error)](locale V) Self {
	f.settings.numeric.Locale = filament.NewProp[string](locale)

	return f.owner
}

// WithoutNumericLocale restores English number formatting.
func (f *Formatting[Self]) WithoutNumericLocale() Self {
	return f.NumericLocale("")
}

// NumericDecimalSeparator replaces the decimal point in Numeric.
func (f *Formatting[Self]) NumericDecimalSeparator[V string | func(ctx *filament.Context) (string, error)](separator V) Self {
	f.settings.numeric.DecimalSeparator = filament.NewProp[string](separator)

	return f.owner
}

// WithoutNumericDecimalSeparator clears the custom decimal separator.
func (f *Formatting[Self]) WithoutNumericDecimalSeparator() Self {
	f.settings.numeric.DecimalSeparator = nil

	return f.owner
}

// NumericThousandsSeparator replaces the comma between thousands in
// Numeric. Empty text removes it.
func (f *Formatting[Self]) NumericThousandsSeparator[V string | func(ctx *filament.Context) (string, error)](separator V) Self {
	f.settings.numeric.ThousandsSeparator = filament.NewProp[string](separator)

	return f.owner
}

// WithoutNumericThousandsSeparator clears the custom thousands separator.
func (f *Formatting[Self]) WithoutNumericThousandsSeparator() Self {
	f.settings.numeric.ThousandsSeparator = nil

	return f.owner
}

// NumericMaxDecimalPlaces shows up to this many decimal places in
// Numeric, without trailing zeros. It takes precedence over
// NumericDecimalPlaces.
func (f *Formatting[Self]) NumericMaxDecimalPlaces[V int | func(ctx *filament.Context) (int, error)](places V) Self {
	f.settings.numeric.MaxDecimalPlaces = filament.NewProp[int](places)

	return f.owner
}

// Money formats a number as an amount of the ISO 4217 currency, USD when
// empty, in English with the currency's decimal places. Other values stay
// unchanged.
func (f *Formatting[Self]) Money[V string | func(ctx *filament.Context) (string, error)](currency V) Self {
	settings := f.settings
	settings.money.Currency = filament.NewProp[string](currency)
	settings.format = func(ctx *filament.Context, state any) (any, error) { return settings.money.Format(ctx, state) }

	return f.owner
}

// MoneyDivideBy divides an amount before Money formats it, such
// as by 100 for cents. Zero leaves it unchanged.
func (f *Formatting[Self]) MoneyDivideBy[V int | func(ctx *filament.Context) (int, error)](divisor V) Self {
	f.settings.money.DivideBy = filament.NewProp[int](divisor)

	return f.owner
}

// MoneyLocale sets the locale for Money.
func (f *Formatting[Self]) MoneyLocale[V string | func(ctx *filament.Context) (string, error)](locale V) Self {
	f.settings.money.Locale = filament.NewProp[string](locale)

	return f.owner
}

// WithoutMoneyLocale restores English money formatting.
func (f *Formatting[Self]) WithoutMoneyLocale() Self {
	return f.MoneyLocale("")
}

// MoneyDecimalPlaces shows this many decimal places in Money
// instead of the currency's.
func (f *Formatting[Self]) MoneyDecimalPlaces[V int | func(ctx *filament.Context) (int, error)](places V) Self {
	f.settings.money.DecimalPlaces = filament.NewProp[int](places)

	return f.owner
}

// Limit shortens each value to length characters, adding LimitEnd
// when it removes any. Zero removes the limit. HTML and Markdown are never
// shortened. Screen readers still announce the shortened text.
func (f *Formatting[Self]) Limit[V int | func(ctx *filament.Context) (int, error)](length V) Self {
	f.settings.characterLimit = filament.NewProp[int](length)

	return f.owner
}

// LimitEnd sets the text Limit adds, `...` by default.
func (f *Formatting[Self]) LimitEnd[V string | func(ctx *filament.Context) (string, error)](end V) Self {
	f.settings.characterLimitEnd = filament.NewProp[string](end)

	return f.owner
}

// Words shortens each value to count words, adding WordsEnd when
// it removes any. Zero removes the limit. HTML and Markdown are never shortened.
func (f *Formatting[Self]) Words[V int | func(ctx *filament.Context) (int, error)](count V) Self {
	f.settings.wordLimit = filament.NewProp[int](count)

	return f.owner
}

// WordsEnd sets the text Words adds, `...` by default.
func (f *Formatting[Self]) WordsEnd[V string | func(ctx *filament.Context) (string, error)](end V) Self {
	f.settings.wordLimitEnd = filament.NewProp[string](end)

	return f.owner
}

// Prefix sets text shown before each value. The callback runs for each value.
func (f *Formatting[Self]) Prefix[V string | func(ctx *filament.Context) (string, error)](prefix V) Self {
	f.settings.prefix = filament.NewProp[string](prefix)

	return f.owner
}

// Suffix sets text shown after each value. The callback runs for each value.
func (f *Formatting[Self]) Suffix[V string | func(ctx *filament.Context) (string, error)](suffix V) Self {
	f.settings.suffix = filament.NewProp[string](suffix)

	return f.owner
}

// HTML renders each value as HTML, which the browser sanitizes.
func (f *Formatting[Self]) HTML[V bool | func(ctx *filament.Context) (bool, error)](html V) Self {
	f.settings.html = filament.NewProp[bool](html)

	return f.owner
}

// Markdown converts each value from Markdown in the browser, then renders it as sanitized HTML.
func (f *Formatting[Self]) Markdown[V bool | func(ctx *filament.Context) (bool, error)](markdown V) Self {
	f.settings.markdown = filament.NewProp[bool](markdown)

	return f.owner
}

// IconColor sets the icon's color. For a list, the callback runs for each item.
func (f *Formatting[Self]) IconColor[V filament.Color | func(ctx *filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) Self {
	f.settings.iconColor = filament.NewProp[filament.Color](color)

	return f.owner
}

// IconPosition places the icon before the value, as by default, or after it.
func (f *Formatting[Self]) IconPosition[V filament.IconPosition | func(ctx *filament.Context) (filament.IconPosition, error) | filament.Expression[filament.IconPosition]](position V) Self {
	f.settings.iconPosition = filament.NewProp[filament.IconPosition](position)

	return f.owner
}

// Badge displays each value as a badge.
func (f *Formatting[Self]) Badge[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](badge V) Self {
	f.settings.badge = filament.NewProp[bool](badge)

	return f.owner
}

// Size sets the font size.
func (f *Formatting[Self]) Size[V filament.TextSize | func(ctx *filament.Context) (filament.TextSize, error) | filament.Expression[filament.TextSize]](size V) Self {
	f.settings.size = filament.NewProp[filament.TextSize](size)

	return f.owner
}

// Weight sets the font weight.
func (f *Formatting[Self]) Weight[V filament.FontWeight | func(ctx *filament.Context) (filament.FontWeight, error) | filament.Expression[filament.FontWeight]](weight V) Self {
	f.settings.weight = filament.NewProp[filament.FontWeight](weight)

	return f.owner
}

// FontFamily sets the font family.
func (f *Formatting[Self]) FontFamily[V filament.FontFamily | func(ctx *filament.Context) (filament.FontFamily, error) | filament.Expression[filament.FontFamily]](family V) Self {
	f.settings.fontFamily = filament.NewProp[filament.FontFamily](family)

	return f.owner
}

// LineClamp truncates the text after this many lines. Zero removes the clamp.
func (f *Formatting[Self]) LineClamp[V int | func(ctx *filament.Context) (int, error)](lines V) Self {
	f.settings.lineClamp = filament.NewProp[int](lines)

	return f.owner
}

// Copyable lets the user copy each value to the clipboard.
func (f *Formatting[Self]) Copyable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](copyable V) Self {
	f.settings.copyable = filament.NewProp[bool](copyable)

	return f.owner
}

// CopyableState sets the text copied instead of each displayed value. The
// callback runs for each value.
func (f *Formatting[Self]) CopyableState[V string | func(ctx *filament.Context) (string, error)](state V) Self {
	f.settings.copyableState = filament.NewProp[string](state)

	return f.owner
}

// CopyMessage sets the message shown after copying, "Copied" by default. Blank text restores it.
func (f *Formatting[Self]) CopyMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) Self {
	f.settings.copyMessage = filament.NewProp[string](message)

	return f.owner
}

// Bulleted puts each item of a list on its own bulleted line.
func (f *Formatting[Self]) Bulleted[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](bulleted V) Self {
	f.settings.bulleted = filament.NewProp[bool](bulleted)

	return f.owner
}

// LimitList shows only this many items of a list. Zero removes the limit.
func (f *Formatting[Self]) LimitList[V int | func(ctx *filament.Context) (int, error)](limit V) Self {
	f.settings.listLimit = filament.NewProp[int](limit)

	return f.owner
}

// ExpandableLimitedList lets the user show the items LimitList
// hides, when each item has its own line.
func (f *Formatting[Self]) ExpandableLimitedList[V bool | func(ctx *filament.Context) (bool, error)](expandable V) Self {
	f.settings.expandableLimitedList = filament.NewProp[bool](expandable)

	return f.owner
}

// Separator splits text state into a list, such as with ",". Empty text
// removes the separator.
func (f *Formatting[Self]) Separator[V string | func(ctx *filament.Context) (string, error)](separator V) Self {
	f.settings.separator = filament.NewProp[string](separator)

	return f.owner
}

func (f *Formatting[Self]) dateTooltip(kind dates.Kind) Self {
	settings := f.settings
	formatter := settings.dateFormatter(&settings.tooltipDateFormats, kind)
	settings.options.Tooltip(func(ctx *filament.Context) (string, error) {
		tooltip, err := formatter(ctx, settings.options.State(ctx))
		if err != nil {
			return "", err
		}

		return numbers.Text(tooltip)
	})

	return f.owner
}

// FormatStateUsing replaces the format, including a date or number format.
// Nil removes it. A [filament.HTMLString] result renders as HTML.
func (s *Settings) FormatStateUsing(format func(ctx *filament.Context, state any) (any, error)) {
	if format == nil {
		s.format = nil

		return
	}
	s.format = func(ctx *filament.Context, state any) (any, error) {
		result, err := format(ctx, state)
		if html, ok := result.(filament.HTMLString); ok {
			return HTML{html}, err
		}

		return result, err
	}
}

// FormatsState reports whether a format is set.
func (s *Settings) FormatsState() bool { return s.format != nil }

// NeedsFormatting reports whether a value needs the server to format it,
// rather than the browser displaying it as it is.
func (s *Settings) NeedsFormatting() bool {
	return s.format != nil || isSet(s.separator) || isPositive(s.characterLimit) || isPositive(s.wordLimit) ||
		isSet(s.prefix) || isSet(s.suffix) || isSet(s.copyableState)
}

// HasCallbacks reports whether a presentation setting needs the server.
func (s *Settings) HasCallbacks() bool {
	return filament.HasCallbacks(
		s.html, s.markdown, s.iconColor, s.iconPosition, s.badge, s.size, s.weight, s.fontFamily, s.lineClamp,
		s.copyable, s.copyMessage, s.bulleted, s.listLimit, s.expandableLimitedList,
	)
}

// Split splits text with the separator into a list.
func (s *Settings) Split(ctx *filament.Context, state any) (any, error) {
	text, ok := state.(string)
	if !ok || !isSet(s.separator) {
		return state, nil
	}
	separator, err := s.separator.Resolve(ctx)
	if err != nil || separator == "" {
		return state, err
	}

	return strings.Split(text, separator), nil
}

// Display is what the settings that apply to every value resolved to.
type Display struct {
	// HTML is whether the values render as HTML, including from Markdown.
	HTML bool
	// CanBreakLines is whether each item of a list can have its own line,
	// which an expandable list needs.
	CanBreakLines bool
}

// Props resolves the settings that decide how every value displays into
// props, leaving out those at the browser's default. Rich content is always HTML.
func (s *Settings) Props(ctx *filament.Context, props map[string]any, listWithLineBreaks filament.Prop[bool], richContent bool) (Display, error) {
	var display Display
	var markdown bool
	var err error
	if richContent {
		display.HTML = true
	} else {
		if display.HTML, err = s.html.Resolve(ctx); err != nil {
			return display, err
		}
		if markdown, err = s.markdown.Resolve(ctx); err != nil {
			return display, err
		}
	}

	if err := choice(ctx, props, s, "iconPosition", s.iconPosition, filament.IconPositionBefore, "icon position", filament.IconPositionBefore, filament.IconPositionAfter); err != nil {
		return display, err
	}
	if _, err := optional(ctx, props, s, "badge", s.badge, false); err != nil {
		return display, err
	}
	if err := choice(ctx, props, s, "size", s.size, "", "text size", filament.TextSizeExtraSmall, filament.TextSizeSmall, filament.TextSizeMedium, filament.TextSizeLarge, filament.TextSizeExtraLarge); err != nil {
		return display, err
	}
	if err := choice(ctx, props, s, "weight", s.weight, "", "font weight", filament.FontWeightThin, filament.FontWeightExtraLight, filament.FontWeightLight, filament.FontWeightNormal, filament.FontWeightMedium, filament.FontWeightSemiBold, filament.FontWeightBold, filament.FontWeightExtraBold, filament.FontWeightBlack); err != nil {
		return display, err
	}
	if err := choice(ctx, props, s, "fontFamily", s.fontFamily, "", "font family", filament.FontFamilySans, filament.FontFamilySerif, filament.FontFamilyMono); err != nil {
		return display, err
	}
	lineClamp, err := Positive(ctx, s.lineClamp, "line clamp")
	if err != nil {
		return display, err
	}
	put(props, s, "lineClamp", lineClamp, s.lineClamp, 0)
	if display.HTML || markdown {
		display.HTML = true
		props["html"] = true
	}
	if markdown {
		props["markdown"] = true
	}

	copyable, err := optional(ctx, props, s, "copyable", s.copyable, false)
	if err != nil {
		return display, err
	}
	// The message is only needed while copying can be on, including in the browser.
	if _, fixed := s.copyable.Value(); copyable || s.options.FollowsExpressions && !fixed && !filament.HasCallbacks(s.copyable) {
		message := filament.OrIfBlank(s.copyMessage, localization.Get(ctx, "filament::components/copyable.messages.copied"))
		copyMessage, err := message.Resolve(ctx)
		if err != nil {
			return display, err
		}
		if s.options.FollowsExpressions {
			props["copyMessage"] = filament.ResolvedProp(copyMessage, message)
		} else {
			props["copyMessage"] = copyMessage
		}
	}

	lineBreaks, err := optional(ctx, props, s, "listWithLineBreaks", listWithLineBreaks, false)
	if err != nil {
		return display, err
	}
	bulleted, err := optional(ctx, props, s, "bulleted", s.bulleted, false)
	if err != nil {
		return display, err
	}
	display.CanBreakLines = lineBreaks || bulleted
	if s.options.FollowsExpressions {
		_, fixedLines := listWithLineBreaks.Value()
		_, fixedBullets := s.bulleted.Value()
		display.CanBreakLines = display.CanBreakLines || (!fixedLines && !filament.HasCallbacks(listWithLineBreaks)) || (!fixedBullets && !filament.HasCallbacks(s.bulleted))
	}

	return display, nil
}

// LimitList shortens list to its limit, unless the user can expand it in the
// browser, and adds the limit or the number of items left out to props.
func (s *Settings) LimitList(ctx *filament.Context, props map[string]any, list []any, display Display) ([]any, error) {
	limit, err := Positive(ctx, s.listLimit, "list limit")
	if err != nil || limit == 0 || len(list) <= limit {
		return list, err
	}
	expandable := false
	if display.CanBreakLines {
		if expandable, err = s.expandableLimitedList.Resolve(ctx); err != nil {
			return nil, err
		}
	}
	if expandable {
		props["limitList"] = limit

		return list, nil
	}
	props["moreListItemsCount"] = len(list) - limit

	return list[:limit], nil
}

// IconColor resolves the icon's color for the value in ctx.
func (s *Settings) IconColor(ctx *filament.Context) (filament.Color, error) {
	color, err := s.iconColor.Resolve(ctx)
	if err != nil {
		return "", err
	}

	return color, validateColor(ctx, color, s.options.Kind)
}

// IconColorProp adds the icon's color to props, leaving it out when unset.
func (s *Settings) IconColorProp(ctx *filament.Context, props map[string]any) error {
	color, err := optional(ctx, props, s, "iconColor", s.iconColor, "")
	if err != nil {
		return err
	}

	return validateColor(ctx, color, s.options.Kind)
}

// Item is one formatted value.
type Item struct {
	Prefix        any    `json:"prefix"`
	Text          any    `json:"text"`
	NumberLocale  string `json:"numberLocale,omitempty"`
	Currency      string `json:"currency,omitempty"`
	Suffix        any    `json:"suffix"`
	CopyableState any    `json:"copyableState"`
}

// FormatItem formats value as text, or [filament.HTMLString], with its
// affixes. label is the enum's label, which replaces the value unless a
// format is set. HTML and Markdown are never shortened.
func (s *Settings) FormatItem(ctx *filament.Context, value any, html bool, label string) (Item, error) {
	var item Item
	if s.format != nil {
		var err error
		if value, err = s.format(ctx.Clone(), value); err != nil {
			return item, err
		}
		_, label = enums.Resolve(ctx, value, nil)
	}
	if label != "" {
		value = label
	}
	if markup, ok := value.(HTML); ok {
		item.Text = markup.HTMLString
	} else {
		number, localized := value.(numbers.Localized)
		if localized {
			value = number.Digits
		}
		text, err := numbers.Text(value)
		if err != nil {
			return item, err
		}
		if !html {
			if text, err = s.shorten(ctx, text); err != nil {
				return item, err
			}
		}
		item.Text = text
		if localized && text == number.Digits {
			item.NumberLocale, item.Currency = number.Locale, number.Currency
		}
	}

	for _, setting := range []struct {
		prop   filament.Prop[string]
		target *any
	}{{s.prefix, &item.Prefix}, {s.suffix, &item.Suffix}, {s.copyableState, &item.CopyableState}} {
		resolved, err := setting.prop.Resolve(ctx)
		if err != nil {
			return item, err
		}
		*setting.target = wire.TextOrNull(resolved)
	}

	return item, nil
}

func (s *Settings) shorten(ctx *filament.Context, text string) (string, error) {
	for _, limit := range []struct {
		count   filament.Prop[int]
		end     filament.Prop[string]
		shorten func(text string, count int, end string) string
	}{{s.characterLimit, s.characterLimitEnd, str.LimitWith}, {s.wordLimit, s.wordLimitEnd, str.WordsWith}} {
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

func (s *Settings) dateFormatter(formats *dates.Formats, kind dates.Kind) func(ctx *filament.Context, state any) (any, error) {
	return func(ctx *filament.Context, state any) (any, error) {
		moment, ok := dates.Parse(state)
		if !ok {
			return state, nil
		}
		timezone, err := s.timezone.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		location, err := time.LoadLocation(cmp.Or(timezone, "UTC"))
		if err != nil {
			return nil, fmt.Errorf("filament: %s timezone: %w", s.options.Component, err)
		}

		return formats.Format(ctx, moment.In(location), kind)
	}
}

// Positive resolves a count that zero turns off.
func Positive(ctx *filament.Context, setting filament.Prop[int], description string) (int, error) {
	value, err := setting.Resolve(ctx)
	if err == nil && value < 0 {
		err = fmt.Errorf("filament: a %s cannot be negative, got %d", description, value)
	}

	return value, err
}

// optional resolves setting into props, left out at the browser's default.
func optional[T comparable](ctx *filament.Context, props map[string]any, s *Settings, name string, setting filament.Prop[T], fallback T) (T, error) {
	value, err := setting.Resolve(ctx)
	if err != nil {
		return value, err
	}
	put(props, s, name, value, setting, fallback)

	return value, nil
}

func put[T comparable](props map[string]any, s *Settings, name string, value T, setting filament.Prop[T], fallback T) {
	switch {
	case s.options.FollowsExpressions:
		props[name] = filament.OptionalProp(value, setting, fallback)
	case value != fallback:
		props[name] = value
	}
}

func choice[T ~string](ctx *filament.Context, props map[string]any, s *Settings, name string, setting filament.Prop[T], fallback T, description string, allowed ...T) error {
	if s.options.FollowsExpressions {
		prop, err := filament.OptionalChoiceProp(ctx, setting, fallback, description, allowed...)
		props[name] = prop

		return err
	}
	value, err := setting.Resolve(ctx)
	if err != nil {
		return err
	}
	if value != "" && !slices.Contains(allowed, value) {
		return fmt.Errorf("filament: unsupported %s [%v]", description, value)
	}
	if value != "" && value != fallback {
		props[name] = value
	}

	return nil
}

func validateColor(ctx *filament.Context, color filament.Color, component string) error {
	if color == "" {
		return nil
	}
	_, err := filament.ColorProp(ctx, filament.NewProp[filament.Color](color), component)

	return err
}

func isPositive(setting filament.Prop[int]) bool {
	value, fixed := setting.Value()

	return !fixed || value > 0
}

func isSet(setting filament.Prop[string]) bool {
	value, fixed := setting.Value()

	return !fixed || value != ""
}

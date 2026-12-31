package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"html"
	"reflect"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/numbers"
	"go.laravel.com/db"
	"go.laravel.com/str"
)

// ListSummarizer is a summary that a list calculates from one of its
// attributes, such as [Sum], or a [Summarizer] with a custom calculation.
type ListSummarizer interface {
	summarizer() *summarizerSettings
}

// SummaryScope names the records a custom calculation summarizes.
type SummaryScope string

const (
	// SummaryScopePage summarizes the records on the current page.
	SummaryScopePage SummaryScope = "page"
	// SummaryScopeAll summarizes every record the list matches.
	SummaryScopeAll SummaryScope = "all"
)

// SummaryRecords describes what a [Summarizer.UsingRecords] calculation
// summarizes in a table whose Records callback supplies its records.
type SummaryRecords struct {
	// Attribute names the summarized column.
	Attribute string
	Scope     SummaryScope
	// Records holds the current page for [SummaryScopePage], and nil otherwise.
	Records []Record
	// Options are the options the table's Records callback received.
	Options ListOptions
}

// summarizerBase holds the settings every summarizer shares.
type summarizerBase[Self any] struct {
	self     Self
	settings summarizerSettings
}

// Summarizer calculates a summary with [Summarizer.Using].
type Summarizer struct{ summarizerBase[*Summarizer] }

// Sum adds up an attribute's values.
type Sum struct{ summarizerBase[*Sum] }

// Count counts the records.
type Count struct{ summarizerBase[*Count] }

// Average averages an attribute's values.
type Average struct{ summarizerBase[*Average] }

// Range shows the lowest and highest of an attribute's values.
type Range struct{ summarizerBase[*Range] }

var (
	_ ListSummarizer = (*Summarizer)(nil)
	_ ListSummarizer = (*Sum)(nil)
	_ ListSummarizer = (*Count)(nil)
	_ ListSummarizer = (*Average)(nil)
	_ ListSummarizer = (*Range)(nil)
)

// NewSummarizer starts a summary without a calculation of its own.
func NewSummarizer() *Summarizer {
	summarizer := &Summarizer{}
	summarizer.self, summarizer.settings.kind = summarizer, summaryCustom

	return summarizer
}

// NewSum adds up the values, formatted as numbers.
func NewSum() *Sum {
	summarizer := &Sum{}
	summarizer.self, summarizer.settings.kind = summarizer, summarySum

	return summarizer.Numeric()
}

// NewCount counts the records, formatted as a number.
func NewCount() *Count {
	summarizer := &Count{}
	summarizer.self, summarizer.settings.kind = summarizer, summaryCount

	return summarizer.Numeric()
}

// NewAverage averages the values, formatted as numbers.
func NewAverage() *Average {
	summarizer := &Average{}
	summarizer.self, summarizer.settings.kind = summarizer, summaryAverage

	return summarizer.Numeric()
}

// NewRange shows the lowest and highest values, leaving out null.
func NewRange() *Range {
	summarizer := &Range{}
	summarizer.self, summarizer.settings.kind = summarizer, summaryRange
	summarizer.settings.excludeNull = resourceSetting[bool](true)

	return summarizer
}

// ID names the summary for the API and for replacing it. It defaults to the
// attribute and the summarizer's kind, such as "amount_sum".
func (b *summarizerBase[Self]) ID(id string) Self { b.settings.id = id; return b.self }

// Using calculates the summary with a callback instead of the built-in
// calculation. The query reads the summarized records from a table named
// after the model's table, where the attribute is a column.
func (b *summarizerBase[Self]) Using[V any](calculate func(ctx context.Context, query *db.Query, attribute string) (V, error)) Self {
	if calculate == nil {
		panic("filament: Using takes a callback, not nil")
	}
	b.settings.using = func(ctx context.Context, query *db.Query, attribute string) (any, error) {
		value, err := calculate(ctx, query, attribute)

		return displayValue(reflect.ValueOf(value)), err
	}

	return b.self
}

// UsingRecords calculates the summary in a table whose Records callback
// supplies its records. Only these summaries appear in such a table.
func (b *summarizerBase[Self]) UsingRecords[V any](calculate func(ctx context.Context, summary SummaryRecords) (V, error)) Self {
	if calculate == nil {
		panic("filament: UsingRecords takes a callback, not nil")
	}
	b.settings.usingRecords = func(ctx context.Context, summary SummaryRecords) (any, error) {
		value, err := calculate(ctx, summary)

		return displayValue(reflect.ValueOf(value)), err
	}

	return b.self
}

// Query narrows the records the summary covers. The query reads from a
// table named after the model's table.
func (b *summarizerBase[Self]) Query(narrow func(ctx context.Context, query *db.Query) *db.Query) Self {
	if narrow == nil {
		panic("filament: Query takes a callback, not nil")
	}
	b.settings.query = narrow

	return b.self
}

// Hidden leaves the summary out, including from the API.
func (b *summarizerBase[Self]) Hidden[V bool | func(context.Context) (bool, error)](condition V) Self {
	b.settings.hidden = resourceSetting[bool](condition)

	return b.self
}

// Visible leaves the summary out unless the condition is true.
func (b *summarizerBase[Self]) Visible[V bool | func(context.Context) (bool, error)](condition V) Self {
	b.settings.visible = resourceSetting[bool](condition)

	return b.self
}

// Label replaces the default label, such as "Sum". An empty label removes it.
func (b *summarizerBase[Self]) Label[V string | func(context.Context) (string, error)](label V) Self {
	b.settings.label = resourceSetting[string](label)

	return b.self
}

// WithoutLabel restores the default label.
func (b *summarizerBase[Self]) WithoutLabel() Self { b.settings.label = nil; return b.self }

// HiddenLabel keeps the label for assistive technology but hides it visually.
func (b *summarizerBase[Self]) HiddenLabel[V bool | func(context.Context) (bool, error)](condition V) Self {
	b.settings.hiddenLabel = resourceSetting[bool](condition)

	return b.self
}

// FormatStateUsing formats the summary on the server as text or [HTMLString].
// Each format replaces the last, including a number format.
func (b *summarizerBase[Self]) FormatStateUsing(format func(ctx context.Context, state any) (any, error)) Self {
	if format == nil {
		panic("filament: FormatStateUsing takes a callback, not nil")
	}
	b.settings.format, b.settings.formatUsing, b.settings.rangeFormat = summaryFormatCustom, format, rangeFormatEndpoints

	return b.self
}

// Numeric formats a number in English with commas between thousands and up
// to three decimal places, or in [Summarizer.NumericLocale]. Other values stay unchanged.
func (b *summarizerBase[Self]) Numeric() Self {
	b.settings.format, b.settings.formatUsing, b.settings.rangeFormat = summaryFormatNumeric, nil, rangeFormatEndpoints

	return b.self
}

// NumericDecimalPlaces shows exactly this many decimal places in [Summarizer.Numeric].
func (b *summarizerBase[Self]) NumericDecimalPlaces[V int | func(context.Context) (int, error)](places V) Self {
	b.settings.decimalPlaces = resourceSetting[int](places)

	return b.self
}

// NumericMaxDecimalPlaces shows up to this many decimal places in
// [Summarizer.Numeric], without trailing zeros. It takes precedence over
// [Summarizer.NumericDecimalPlaces].
func (b *summarizerBase[Self]) NumericMaxDecimalPlaces[V int | func(context.Context) (int, error)](places V) Self {
	b.settings.maxDecimalPlaces = resourceSetting[int](places)

	return b.self
}

// NumericLocale sets the locale for [Summarizer.Numeric] unless custom separators are set.
func (b *summarizerBase[Self]) NumericLocale[V string | func(context.Context) (string, error)](locale V) Self {
	b.settings.numberLocale = resourceSetting[string](locale)

	return b.self
}

// NumericDecimalSeparator replaces the decimal point in [Summarizer.Numeric].
func (b *summarizerBase[Self]) NumericDecimalSeparator[V string | func(context.Context) (string, error)](separator V) Self {
	b.settings.decimalSeparator = resourceSetting[string](separator)

	return b.self
}

// NumericThousandsSeparator replaces the comma between thousands in
// [Summarizer.Numeric]. Empty text removes it.
func (b *summarizerBase[Self]) NumericThousandsSeparator[V string | func(context.Context) (string, error)](separator V) Self {
	b.settings.thousandsSeparator = resourceSetting[string](separator)

	return b.self
}

// Money formats a number as an amount of the ISO 4217 currency, USD when
// empty, with the currency's decimal places, in English or [Summarizer.MoneyLocale].
func (b *summarizerBase[Self]) Money[V string | func(context.Context) (string, error)](currency V) Self {
	b.settings.format, b.settings.formatUsing, b.settings.rangeFormat = summaryFormatMoney, nil, rangeFormatEndpoints
	b.settings.currency = resourceSetting[string](currency)

	return b.self
}

// MoneyDivideBy divides an amount before [Summarizer.Money] formats it,
// such as by 100 for cents. Zero leaves it unchanged.
func (b *summarizerBase[Self]) MoneyDivideBy[V int | func(context.Context) (int, error)](divisor V) Self {
	b.settings.divideBy = resourceSetting[int](divisor)

	return b.self
}

// MoneyLocale sets the locale for [Summarizer.Money].
func (b *summarizerBase[Self]) MoneyLocale[V string | func(context.Context) (string, error)](locale V) Self {
	b.settings.moneyLocale = resourceSetting[string](locale)

	return b.self
}

// MoneyDecimalPlaces shows this many decimal places in [Summarizer.Money]
// instead of the currency's.
func (b *summarizerBase[Self]) MoneyDecimalPlaces[V int | func(context.Context) (int, error)](places V) Self {
	b.settings.moneyDecimalPlaces = resourceSetting[int](places)

	return b.self
}

// Limit shortens the text to length characters, adding [Summarizer.LimitEnd]
// when it removes any. Zero removes the limit. HTML and Markdown are never shortened.
func (b *summarizerBase[Self]) Limit[V int | func(context.Context) (int, error)](length V) Self {
	b.settings.limit = resourceSetting[int](length)

	return b.self
}

// LimitEnd sets the text [Summarizer.Limit] adds, `...` by default.
func (b *summarizerBase[Self]) LimitEnd[V string | func(context.Context) (string, error)](end V) Self {
	b.settings.limitEnd = resourceSetting[string](end)

	return b.self
}

// Prefix sets text shown before the summary.
func (b *summarizerBase[Self]) Prefix[V string | func(context.Context) (string, error)](prefix V) Self {
	b.settings.prefix = resourceSetting[string](prefix)

	return b.self
}

// Suffix sets text shown after the summary.
func (b *summarizerBase[Self]) Suffix[V string | func(context.Context) (string, error)](suffix V) Self {
	b.settings.suffix = resourceSetting[string](suffix)

	return b.self
}

// Placeholder replaces an empty summary, such as the sum of no values.
func (b *summarizerBase[Self]) Placeholder[V string | func(context.Context) (string, error)](placeholder V) Self {
	b.settings.placeholder = resourceSetting[string](placeholder)

	return b.self
}

// HTML renders the summary as HTML, which the browser sanitizes.
func (b *summarizerBase[Self]) HTML[V bool | func(context.Context) (bool, error)](condition V) Self {
	b.settings.html = resourceSetting[bool](condition)

	return b.self
}

// Markdown converts the summary from Markdown in the browser, then renders it as sanitized HTML.
func (b *summarizerBase[Self]) Markdown[V bool | func(context.Context) (bool, error)](condition V) Self {
	b.settings.markdown = resourceSetting[bool](condition)

	return b.self
}

func (b *summarizerBase[Self]) summarizer() *summarizerSettings { return &b.settings }

// ExcludeNull leaves null out of the lowest value, which it otherwise is when
// any record has none.
func (r *Range) ExcludeNull[V bool | func(context.Context) (bool, error)](condition V) *Range {
	r.settings.excludeNull = resourceSetting[bool](condition)

	return r
}

// MinimalDateTimeDifference shows the dates of a range, with their times
// only when both fall on the same day.
func (r *Range) MinimalDateTimeDifference() *Range {
	r.settings.format, r.settings.formatUsing, r.settings.rangeFormat = summaryFormatNone, nil, rangeFormatDateTime

	return r
}

// MinimalTextualDifference shortens both ends of a text range to their first
// differing character.
func (r *Range) MinimalTextualDifference() *Range {
	r.settings.format, r.settings.formatUsing, r.settings.rangeFormat = summaryFormatNone, nil, rangeFormatTextual

	return r
}

// MinimalDateTimeDifferenceTimezone sets the IANA time zone that
// [Range.MinimalDateTimeDifference] displays timestamps in, UTC by default.
// Calendar dates never move.
func (r *Range) MinimalDateTimeDifferenceTimezone[V string | func(context.Context) (string, error)](timezone V) *Range {
	r.settings.timezone = resourceSetting[string](timezone)

	return r
}

type summaryKind uint8

const (
	summaryCustom summaryKind = iota
	summaryCount
	summarySum
	summaryAverage
	summaryRange
)

type summaryFormat uint8

const (
	summaryFormatNone summaryFormat = iota
	summaryFormatNumeric
	summaryFormatMoney
	summaryFormatCustom
)

type rangeFormat uint8

const (
	rangeFormatEndpoints rangeFormat = iota
	rangeFormatDateTime
	rangeFormatTextual
)

// Settings are copied when a list adds a summarizer, so later changes to the
// builder don't reach a shared list.
type summarizerSettings struct {
	kind                                         summaryKind
	id                                           string
	using                                        func(context.Context, *db.Query, string) (any, error)
	usingRecords                                 func(context.Context, SummaryRecords) (any, error)
	query                                        func(context.Context, *db.Query) *db.Query
	hidden, visible, hiddenLabel, html, markdown func(context.Context) (bool, error)
	excludeNull                                  func(context.Context) (bool, error)
	label, prefix, suffix, placeholder, limitEnd func(context.Context) (string, error)
	decimalSeparator, thousandsSeparator         func(context.Context) (string, error)
	currency, timezone                           func(context.Context) (string, error)
	numberLocale, moneyLocale                    func(context.Context) (string, error)
	limit, decimalPlaces, maxDecimalPlaces       func(context.Context) (int, error)
	divideBy, moneyDecimalPlaces                 func(context.Context) (int, error)
	format                                       summaryFormat
	formatUsing                                  func(context.Context, any) (any, error)
	rangeFormat                                  rangeFormat
}

type summarySelect struct {
	alias, sql string
}

var (
	summaryID      = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9_-]*$`)
	summaryInteger = regexp.MustCompile(`^-?\d+$`)
	calendarDate   = regexp.MustCompile(`^\d{4}-\d{2}-\d{2}$`)
)

func (s *summarizerSettings) defaultID(attribute string) string {
	kind := [...]string{"summarizer", "count", "sum", "average", "range"}[s.kind]

	return strings.ReplaceAll(attribute, ".", "_") + "_" + kind
}

func (s *summarizerSettings) isHidden(ctx context.Context) (bool, error) {
	hidden, err := resolveSummarySetting(ctx, s.hidden, false)
	if err != nil || hidden {
		return hidden, err
	}
	visible, err := resolveSummarySetting(ctx, s.visible, true)

	return !visible, err
}

// narrow applies the summary's Query to the summarized records.
func (s *summarizerSettings) narrow(ctx context.Context, query *db.Query) (*db.Query, error) {
	if s.query == nil {
		return query, nil
	}
	narrowed := s.query(ctx, query)
	if narrowed == nil {
		return nil, errors.New("filament: a summary query must return the query, not nil")
	}

	return narrowed, nil
}

// selects writes the built-in calculation's aggregates of the quoted column.
func (s *summarizerSettings) selects(ctx context.Context, column string) ([]summarySelect, error) {
	switch s.kind {
	case summaryCount:
		return []summarySelect{{"count", "count(*)"}}, nil
	case summarySum:
		return []summarySelect{{"sum", "sum(" + column + ")"}}, nil
	case summaryAverage:
		return []summarySelect{{"average", "avg(" + column + ")"}}, nil
	case summaryRange:
		exclude, err := s.excludeNull(ctx)
		minimum := "min(" + column + ")"
		if !exclude {
			// Including null makes it the lowest value, as it sorts first.
			minimum = "case when count(*) > count(" + column + ") then null else " + minimum + " end"
		}

		return []summarySelect{{"minimum", minimum}, {"maximum", "max(" + column + ")"}}, err
	}

	return nil, nil
}

// stateFromSelected reads the aggregates selected under the prefix.
func (s *summarizerSettings) stateFromSelected(row map[string]any, prefix string) any {
	switch s.kind {
	case summaryCount:
		count, _ := summaryNumber(row[prefix+"count"]).(int64)

		return count
	case summarySum:
		// The sum of no values is null, not zero.
		return summaryNumber(row[prefix+"sum"])
	case summaryAverage:
		if average, integer := summaryNumber(row[prefix+"average"]).(int64); integer {
			return float64(average)
		}

		return summaryNumber(row[prefix+"average"])
	case summaryRange:
		return [2]any{summaryValue(row[prefix+"minimum"]), summaryValue(row[prefix+"maximum"])}
	}

	return nil
}

func (s *summarizerSettings) resolveLabel(ctx context.Context) (string, bool, error) {
	if s.label != nil {
		label, err := s.label(ctx)

		return label, label != "", err
	}
	key := map[summaryKind]string{summaryCount: "count", summarySum: "sum", summaryAverage: "average"}[s.kind]
	if key == "" {
		return "", false, nil
	}

	return localization.Get(ctx, "filament-tables::table.summary.summarizers."+key+".label"), true, nil
}

// value describes one summary under its column.
func (s *summarizerSettings) value(ctx context.Context, state any) (map[string]any, error) {
	label, labelled, err := s.resolveLabel(ctx)
	if err != nil {
		return nil, err
	}
	var value map[string]any
	if s.kind == summaryRange {
		endpoints, _ := state.([2]any)
		if value, err = s.formatRange(ctx, endpoints); err != nil {
			return nil, err
		}
		// An empty range shows the placeholder.
		if len(value["range"].([]string)) == 0 {
			if value, err = s.formatState(ctx, nil, false); err != nil {
				return nil, err
			}
		}
	} else if value, err = s.formatState(ctx, state, true); err != nil {
		return nil, err
	}
	if labelled {
		value["label"] = label
	}
	hidden, err := resolveSummarySetting(ctx, s.hiddenLabel, false)
	if hidden {
		value["labelHidden"] = true
	}

	return value, err
}

// formatState formats a raw state with the summary's own formatting. HTML
// and Markdown stay as text for the browser to sanitize and render. With
// localize, a number in a locale is rounded, ungrouped digits for the browser
// to localize; other text around it keeps English formatting.
func (s *summarizerSettings) formatState(ctx context.Context, state any, localize bool) (map[string]any, error) {
	markdown, err := resolveSummarySetting(ctx, s.markdown, false)
	if err != nil {
		return nil, err
	}
	isHTML, err := resolveSummarySetting(ctx, s.html, false)
	if err != nil {
		return nil, err
	}
	isHTML = isHTML || markdown
	formatted, err := s.formatValue(ctx, state, localize)
	if err != nil {
		return nil, err
	}
	number, localized := formatted.(numbers.Localized)
	if localized {
		formatted = number.Digits
	}
	prefix, err := resolveSummarySetting(ctx, s.prefix, "")
	if err != nil {
		return nil, err
	}
	suffix, err := resolveSummarySetting(ctx, s.suffix, "")
	if err != nil {
		return nil, err
	}

	if content, ok := formatted.(HTMLString); ok {
		if strings.TrimSpace(content.Plain()) == "" {
			return s.placeholderState(ctx)
		}

		return map[string]any{"state": HTMLString(html.EscapeString(prefix) + string(content) + html.EscapeString(suffix))}, nil
	}
	// An empty summary, such as the average of no records, is an empty string under HTML formatting too.
	text, err := stringifySummary(formatted)
	if err != nil {
		return nil, err
	}
	if !isHTML {
		limit, err := resolveSummarySetting(ctx, s.limit, 0)
		if err != nil {
			return nil, err
		}
		if limit > 0 {
			end, err := resolveSummarySetting(ctx, s.limitEnd, "...")
			if err != nil {
				return nil, err
			}
			text = str.LimitWith(text, limit, end)
		}
	}
	visible := text
	if isHTML {
		visible = HTMLString(text).Plain()
	}
	if strings.TrimSpace(visible) == "" {
		return s.placeholderState(ctx)
	}
	// The browser localizes plain digits, adding the prefix and suffix around them.
	if localized && (isHTML || text != number.Digits) {
		return s.formatState(ctx, state, false)
	}
	if localized {
		value := map[string]any{"state": text, "numberLocale": number.Locale}
		for key, setting := range map[string]string{"currency": number.Currency, "prefix": prefix, "suffix": suffix} {
			if setting != "" {
				value[key] = setting
			}
		}

		return value, nil
	}
	if !isHTML {
		return map[string]any{"state": prefix + text + suffix}, nil
	}
	value := map[string]any{"state": html.EscapeString(prefix) + text + html.EscapeString(suffix), "html": true}
	if markdown {
		value["state"], value["markdown"] = prefix+text+suffix, true
	}

	return value, nil
}

func (s *summarizerSettings) placeholderState(ctx context.Context) (map[string]any, error) {
	placeholder, err := resolveSummarySetting(ctx, s.placeholder, "")
	if err != nil || placeholder == "" {
		return map[string]any{"state": nil}, err
	}

	return map[string]any{"state": placeholder}, nil
}

func (s *summarizerSettings) formatValue(ctx context.Context, state any, localize bool) (any, error) {
	switch s.format {
	case summaryFormatCustom:
		return s.formatUsing(ctx, state)
	case summaryFormatNumeric:
		format := numbers.Numeric[context.Context]{
			DecimalPlaces:      numberSetting(s.decimalPlaces),
			MaxDecimalPlaces:   numberSetting(s.maxDecimalPlaces),
			DecimalSeparator:   numberSetting(s.decimalSeparator),
			ThousandsSeparator: numberSetting(s.thousandsSeparator),
		}
		if localize {
			format.Locale = numberSetting(s.numberLocale)
		}

		return format.Format(ctx, state)
	case summaryFormatMoney:
		format := numbers.Money[context.Context]{
			Currency:      numberSetting(s.currency),
			DivideBy:      numberSetting(s.divideBy),
			DecimalPlaces: numberSetting(s.moneyDecimalPlaces),
		}
		if localize {
			format.Locale = numberSetting(s.moneyLocale)
		}

		return format.Format(ctx, state)
	}

	return state, nil
}

// summarySetting resolves a summary setting for the shared number formats.
type summarySetting[T any] func(context.Context) (T, error)

func (s summarySetting[T]) Resolve(ctx context.Context) (T, error) { return s(ctx) }

func numberSetting[T any](setting func(context.Context) (T, error)) numbers.Setting[context.Context, T] {
	if setting == nil {
		return nil
	}

	return summarySetting[T](setting)
}

// formatRange formats the lowest and highest values, showing a single value once.
func (s *summarizerSettings) formatRange(ctx context.Context, state [2]any) (map[string]any, error) {
	if s.rangeFormat != rangeFormatEndpoints {
		var endpoints []string
		var err error
		if s.rangeFormat == rangeFormatDateTime {
			endpoints, err = s.formatDateRange(ctx, state)
		} else {
			endpoints, err = formatTextualRange(state)
		}
		if err != nil {
			return nil, err
		}
		prefix, err := resolveSummarySetting(ctx, s.prefix, "")
		if err != nil {
			return nil, err
		}
		suffix, err := resolveSummarySetting(ctx, s.suffix, "")
		for index, endpoint := range endpoints {
			endpoints[index] = prefix + endpoint + suffix
		}

		return map[string]any{"range": endpoints}, err
	}

	return s.formatEndpoints(ctx, state, true)
}

// formatEndpoints formats each endpoint as a state. Localized endpoints share
// the range's locale, so a range localizes only when every endpoint does.
func (s *summarizerSettings) formatEndpoints(ctx context.Context, state [2]any, localize bool) (map[string]any, error) {
	endpoints := []string{}
	value := map[string]any{}
	localized := 0
	for _, endpoint := range state {
		if blankSummary(endpoint) {
			continue
		}
		formatted, err := s.formatState(ctx, endpoint, localize)
		if err != nil {
			return nil, err
		}
		if _, found := formatted["numberLocale"]; found {
			localized++
			for _, key := range []string{"numberLocale", "currency", "prefix", "suffix"} {
				if setting, found := formatted[key]; found {
					value[key] = setting
				}
			}
		}
		var text string
		switch value := formatted["state"].(type) {
		case HTMLString:
			text = value.Plain()
		case string:
			text = value
			if formatted["html"] == true {
				text = HTMLString(value).Plain()
			}
		}
		endpoints = append(endpoints, text)
	}
	if localized > 0 && localized < len(endpoints) {
		return s.formatEndpoints(ctx, state, false)
	}
	if len(endpoints) == 2 && endpoints[0] == endpoints[1] {
		endpoints = endpoints[:1]
	}
	value["range"] = endpoints

	return value, nil
}

func (s *summarizerSettings) formatDateRange(ctx context.Context, state [2]any) ([]string, error) {
	timezone, err := resolveSummarySetting(ctx, s.timezone, "")
	if err != nil {
		return nil, err
	}
	location, err := time.LoadLocation(cmp.Or(timezone, "UTC"))
	if err != nil {
		return nil, fmt.Errorf("filament: summary timezone: %w", err)
	}
	var filled []any
	for _, value := range state {
		if !blankSummary(value) {
			filled = append(filled, value)
		}
	}
	var moments []time.Time
	for _, value := range filled {
		moment, ok := parseDate(value)
		if !ok {
			texts := make([]string, len(filled))
			for index, value := range filled {
				if texts[index], err = stringifySummary(value); err != nil {
					return nil, err
				}
			}

			return texts, nil
		}
		// A calendar date has no time zone, so it never moves to another day.
		if text, isText := value.(string); !isText || !calendarDate.MatchString(text) {
			moment = moment.In(location)
		}
		moments = append(moments, moment)
	}
	if len(moments) == 2 && moments[0].Format(time.DateOnly) != moments[1].Format(time.DateOnly) {
		return []string{shortDate(ctx, moments[0], ""), shortDate(ctx, moments[1], "")}, nil
	}
	texts := make([]string, 0, len(moments))
	for _, moment := range moments {
		if text := shortDate(ctx, moment, " 15:04:05"); len(texts) == 0 || texts[0] != text {
			texts = append(texts, text)
		}
	}

	return texts, nil
}

func formatTextualRange(state [2]any) ([]string, error) {
	from, err := stringifySummary(state[0])
	if err != nil {
		return nil, err
	}
	to, err := stringifySummary(state[1])
	if err != nil {
		return nil, err
	}
	from, to = strings.TrimSpace(from), strings.TrimSpace(to)
	if from == to || from == "" || to == "" {
		var texts []string
		for _, text := range []string{from, to} {
			if text != "" && (len(texts) == 0 || texts[0] != text) {
				texts = append(texts, text)
			}
		}

		if texts == nil {
			texts = []string{}
		}

		return texts, nil
	}
	fromCharacters, toCharacters := []rune(from), []rune(to)
	length := min(len(fromCharacters), len(toCharacters))
	index := 0
	for index < length && strings.EqualFold(string(fromCharacters[index]), string(toCharacters[index])) {
		index++
	}
	// Keep the first differing character, or one more character of the longer text.
	end := min(index, length-1) + 1
	if index == length {
		end = length + 1
	}

	return []string{string(fromCharacters[:min(end, len(fromCharacters))]), string(toCharacters[:min(end, len(toCharacters))])}, nil
}

func blankSummary(value any) bool {
	if text, ok := value.(string); ok {
		return strings.TrimSpace(text) == ""
	}

	return value == nil
}

// stringifySummary writes a value as text, with the label of an enum.
func stringifySummary(value any) (string, error) {
	if label, ok := value.(HasLabel); ok {
		return label.Label(), nil
	}

	return numbers.Text(value)
}

// summaryValue turns database bytes into text.
func summaryValue(value any) any {
	if bytes, ok := value.([]byte); ok {
		return string(bytes)
	}

	return value
}

// summaryNumber converts a database number to an int64 or float64, keeping nil.
func summaryNumber(value any) any {
	switch typed := summaryValue(value).(type) {
	case nil:
		return nil
	case int64, float64:
		return typed
	case string:
		text := strings.TrimSpace(typed)
		if summaryInteger.MatchString(text) && len(strings.TrimPrefix(text, "-")) < 19 {
			number, err := strconv.ParseInt(text, 10, 64)
			if err == nil {
				return number
			}
		}
		if number, err := strconv.ParseFloat(text, 64); err == nil {
			return number
		}

		return nil
	}
	number := reflect.ValueOf(value)
	switch number.Kind() {
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return number.Int()
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64:
		return int64(number.Uint())
	case reflect.Float32:
		return number.Float()
	}

	return nil
}

func resolveSummarySetting[T any](ctx context.Context, setting func(context.Context) (T, error), fallback T) (T, error) {
	if setting == nil {
		return fallback, nil
	}

	return setting(ctx)
}

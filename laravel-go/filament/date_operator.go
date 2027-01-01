package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"slices"
	"strconv"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/date"
	"go.laravel.com/db"
)

const dateOperatorKey = "filament-query-builder::query-builder.operators.date."

// NewIsAfterOperator matches values on or after a date, a time or the start of a rolling window.
func NewIsAfterOperator() *Operator { return dateOperator("isAfter").operator("is_after") }

// NewIsBeforeOperator matches values on or before a date, a time or the start of a rolling window.
func NewIsBeforeOperator() *Operator { return dateOperator("isBefore").operator("is_before") }

// NewIsDateOperator matches one calendar day.
func NewIsDateOperator() *Operator { return dateOperator("isDate").operator("is_date") }

// NewIsMonthOperator matches a month of any year, read from the stored value.
func NewIsMonthOperator() *Operator { return dateOperator("isMonth").operator("is_month") }

// NewIsYearOperator matches a calendar year.
func NewIsYearOperator() *Operator { return dateOperator("isYear").operator("is_year") }

// dateOperator matches a half-open range of dates or times, or a month.
// Inverse rules match values outside it.
type dateOperator string

var _ operatorComparison = dateOperator("")

func (d dateOperator) operator(key string) *Operator {
	operator := NewOperator(string(d))
	key = dateOperatorKey + key
	operator.Label(operatorLabels(key))
	operator.translationKey, operator.comparison = key, d

	return operator
}

// datePreset counts from now. Presets with instants only make sense with a time.
type datePreset struct {
	name    string
	instant bool
	from    func(now time.Time) time.Time
}

var datePresets = []datePreset{
	{"past_decade", false, func(now time.Time) time.Time { return date.AddYears(now, -10) }},
	{"past_5_years", false, func(now time.Time) time.Time { return date.AddYears(now, -5) }},
	{"past_2_years", false, func(now time.Time) time.Time { return date.AddYears(now, -2) }},
	{"past_year", false, func(now time.Time) time.Time { return date.AddYears(now, -1) }},
	{"past_6_months", false, func(now time.Time) time.Time { return date.AddMonths(now, -6) }},
	{"past_quarter", false, func(now time.Time) time.Time { return date.AddMonths(now, -3) }},
	{"past_month", false, func(now time.Time) time.Time { return date.AddMonths(now, -1) }},
	{"past_2_weeks", false, func(now time.Time) time.Time { return now.AddDate(0, 0, -14) }},
	{"past_week", false, func(now time.Time) time.Time { return now.AddDate(0, 0, -7) }},
	{"past_hour", true, func(now time.Time) time.Time { return now.Add(-time.Hour) }},
	{"past_minute", true, func(now time.Time) time.Time { return now.Add(-time.Minute) }},
	{"this_decade", false, func(now time.Time) time.Time { return startOf(now, now.Year()-now.Year()%10, time.January, 1, 0, 0) }},
	{"this_year", false, func(now time.Time) time.Time { return startOf(now, now.Year(), time.January, 1, 0, 0) }},
	{"this_quarter", false, func(now time.Time) time.Time {
		return startOf(now, now.Year(), (now.Month()-1)/3*3+1, 1, 0, 0)
	}},
	{"this_month", false, func(now time.Time) time.Time { return startOf(now, now.Year(), now.Month(), 1, 0, 0) }},
	{"today", false, func(now time.Time) time.Time { return startOf(now, now.Year(), now.Month(), now.Day(), 0, 0) }},
	{"this_hour", true, func(now time.Time) time.Time {
		return startOf(now, now.Year(), now.Month(), now.Day(), now.Hour(), 0)
	}},
	{"this_minute", true, func(now time.Time) time.Time {
		return startOf(now, now.Year(), now.Month(), now.Day(), now.Hour(), now.Minute())
	}},
	{"next_minute", true, func(now time.Time) time.Time { return now.Add(time.Minute) }},
	{"next_hour", true, func(now time.Time) time.Time { return now.Add(time.Hour) }},
	{"next_week", false, func(now time.Time) time.Time { return now.AddDate(0, 0, 7) }},
	{"next_2_weeks", false, func(now time.Time) time.Time { return now.AddDate(0, 0, 14) }},
	{"next_month", false, func(now time.Time) time.Time { return date.AddMonths(now, 1) }},
	{"next_quarter", false, func(now time.Time) time.Time { return date.AddMonths(now, 3) }},
	{"next_6_months", false, func(now time.Time) time.Time { return date.AddMonths(now, 6) }},
	{"next_year", false, func(now time.Time) time.Time { return date.AddYears(now, 1) }},
	{"next_2_years", false, func(now time.Time) time.Time { return date.AddYears(now, 2) }},
	{"next_5_years", false, func(now time.Time) time.Time { return date.AddYears(now, 5) }},
	{"next_decade", false, func(now time.Time) time.Time { return date.AddYears(now, 10) }},
}

// dateUnit has its average length in seconds, which limits custom offsets.
type dateUnit struct {
	name    string
	seconds int64
	add     func(now time.Time, count int) time.Time
}

var dateUnits = []dateUnit{
	{"second", 1, func(now time.Time, count int) time.Time { return addSeconds(now, int64(count)) }},
	{"minute", 60, func(now time.Time, count int) time.Time { return addSeconds(now, int64(count)*60) }},
	{"hour", 3_600, func(now time.Time, count int) time.Time { return addSeconds(now, int64(count)*3_600) }},
	{"day", 86_400, func(now time.Time, count int) time.Time { return now.AddDate(0, 0, count) }},
	{"week", 604_800, func(now time.Time, count int) time.Time { return now.AddDate(0, 0, 7*count) }},
	{"month", 2_629_746, date.AddMonths},
	{"quarter", 7_889_238, func(now time.Time, count int) time.Time { return date.AddMonths(now, 3*count) }},
	{"year", 31_556_952, date.AddYears},
}

const maxDateOffset = 10_000 * 31_556_952

// The first three units are times of day.
const timeUnits = 3

func startOf(now time.Time, year int, month time.Month, day, hour, minute int) time.Time {
	return time.Date(year, month, day, hour, minute, 0, 0, now.Location())
}

// addSeconds avoids overflowing a time.Duration for offsets of thousands of years.
func addSeconds(now time.Time, seconds int64) time.Time {
	return time.Unix(now.Unix()+seconds, 0).In(now.Location())
}

// dateSelection is a date operator's validated settings in its constraint's time zone.
type dateSelection struct {
	operator dateOperator
	settings map[string]any
	hasTime  bool
	timezone string
	zone     *time.Location
}

func (d dateOperator) selection(ctx context.Context, constraint *Constraint, settings map[string]any) (dateSelection, error) {
	selection := dateSelection{operator: d, settings: settings}
	var err error
	if selection.hasTime, err = constraint.hasTime(ctx); err != nil {
		return selection, err
	}
	if selection.timezone, err = constraint.timezone(ctx); err != nil {
		return selection, err
	}
	selection.timezone = cmp.Or(selection.timezone, "UTC")
	if selection.zone, err = time.LoadLocation(selection.timezone); err != nil {
		return selection, fmt.Errorf("filament: date constraint time zone: %w", err)
	}

	return selection, nil
}

func (s dateSelection) setting(key string) (string, error) {
	switch value := s.settings[key].(type) {
	case string:
		return value, nil
	case nil:
		return "", fmt.Errorf("filament: the date operator needs a %q setting", key)
	default:
		return fmt.Sprint(value), nil
	}
}

func (s dateSelection) number(key string) (int, error) {
	text, err := s.setting(key)
	if err != nil {
		return 0, err
	}

	return strconv.Atoi(text)
}

func calendarDay(year int, month time.Month, day int) time.Time {
	return time.Date(year, month, day, 0, 0, 0, 0, time.UTC)
}

// startOfDay is midnight at the start of a calendar day in the constraint's
// time zone, in UTC, or nil after the year 9999.
func (s dateSelection) startOfDay(day time.Time) *time.Time {
	if day.Year() > 9999 {
		return nil
	}
	start := calendarDay(day.Year(), day.Month(), day.Day())
	if s.hasTime {
		start = time.Date(day.Year(), day.Month(), day.Day(), 0, 0, 0, 0, s.zone).UTC()
	}

	return &start
}

func (s dateSelection) nextDay(day time.Time) *time.Time { return s.startOfDay(day.AddDate(0, 0, 1)) }

func (s dateSelection) calendarSetting(key string) (time.Time, error) {
	text, err := s.setting(key)
	if err != nil {
		return time.Time{}, err
	}

	return time.Parse(time.DateOnly, text)
}

// point is the selected calendar date, or the selected time in UTC.
func (s dateSelection) point(ctx context.Context) (time.Time, bool, error) {
	switch s.operator {
	case "isDate":
		day, err := s.calendarSetting("date")

		return day, false, err
	case "isYear":
		year, err := s.number("year")

		return calendarDay(year, time.January, 1), false, err
	}
	if s.settings["mode"] != "relative" {
		if !s.hasTime {
			day, err := s.calendarSetting("date")

			return day, false, err
		}
		text, err := s.setting("date")
		if err != nil {
			return time.Time{}, false, err
		}
		// The date-time picker submits its local time and stores it in UTC.
		moment, err := time.Parse(time.DateTime, text)

		return moment, true, err
	}
	now := date.Now(ctx).In(s.zone).Truncate(time.Second)
	preset, err := s.setting("preset")
	if err != nil {
		return time.Time{}, false, err
	}
	var moment time.Time
	var instant bool
	if preset == "custom" {
		name, err := s.setting("relative_unit")
		if err != nil {
			return time.Time{}, false, err
		}
		index := slices.IndexFunc(dateUnits, func(unit dateUnit) bool { return unit.name == name })
		if index < 0 {
			return time.Time{}, false, fmt.Errorf("filament: unknown date unit %q", name)
		}
		count, err := s.number("relative_value")
		if err != nil {
			return time.Time{}, false, err
		}
		// Keep huge offsets out of range instead of wrapping them.
		if int64(count) > maxDateOffset/dateUnits[index].seconds {
			return calendarDay(10_000, time.January, 1), false, nil
		}
		if tense, _ := s.setting("tense"); tense != "future" {
			count = -count
		}
		moment, instant = dateUnits[index].add(now, count), index < timeUnits
	} else {
		index := slices.IndexFunc(datePresets, func(candidate datePreset) bool { return candidate.name == preset })
		if index < 0 {
			return time.Time{}, false, fmt.Errorf("filament: unknown date preset %q", preset)
		}
		moment, instant = datePresets[index].from(now), datePresets[index].instant
	}
	if instant {
		return moment.UTC(), true, nil
	}

	return calendarDay(moment.Year(), moment.Month(), moment.Day()), false, nil
}

// bounds are the first matching value and the first value after the range.
// Nil leaves a side open.
func (s dateSelection) bounds(ctx context.Context) (from, until *time.Time, err error) {
	point, instant, err := s.point(ctx)
	if err != nil {
		return nil, nil, err
	}
	switch s.operator {
	case "isAfter":
		if instant {
			return &point, nil, nil
		}

		return s.startOfDay(point), nil, nil
	case "isBefore":
		// The selected day or second is included.
		if instant {
			next := point.Add(time.Second)

			return nil, &next, nil
		}

		return nil, s.nextDay(point), nil
	case "isYear":
		return s.startOfDay(point), s.startOfDay(point.AddDate(1, 0, 0)), nil
	}

	return s.startOfDay(point), s.nextDay(point), nil
}

func (s dateSelection) format(ctx context.Context, moment time.Time, withTime bool) string {
	if withTime {
		return localization.FormatDate(ctx, moment.In(s.zone), "Mon, Jan 2, 2006 15:04:05")
	}

	return localization.FormatDate(ctx, moment, "Jan 2, 2006")
}

func monthLabel(ctx context.Context, month time.Month) string {
	return localization.FormatDate(ctx, calendarDay(2000, month, 1), "January")
}

func (d dateOperator) form(ctx context.Context, constraint *Constraint) ([]Component, error) {
	if fields.NewQueryBuilderField == nil {
		return nil, errors.New("filament: date constraints need package github.com/filamentphp/filament-laravel-go/forms")
	}
	selection, err := d.selection(ctx, constraint, nil)
	if err != nil {
		return nil, err
	}
	label := func(key string) string { return localization.Get(ctx, dateOperatorKey+key) }
	field := func(settings fields.QueryBuilderField) Component {
		return fields.NewQueryBuilderField(settings).(Component)
	}
	switch d {
	case "isMonth":
		months := make([][2]string, 12)
		for index := range months {
			months[index] = [2]string{strconv.Itoa(index + 1), monthLabel(ctx, time.Month(index+1))}
		}

		return []Component{field(fields.QueryBuilderField{Name: "month", Label: label("form.month.label"), Options: months, Required: true})}, nil
	case "isYear":
		return []Component{NewTextInput("year").Label(label("form.year.label")).Integer().MinValue(1).MaxValue(9999).Required(true)}, nil
	case "isDate":
		return []Component{field(fields.QueryBuilderField{Name: "date", Label: label("form.date.label"), Required: true})}, nil
	}
	var presets, units [][2]string
	for _, preset := range datePresets {
		if selection.hasTime || !preset.instant {
			presets = append(presets, [2]string{preset.name, label("presets." + preset.name)})
		}
	}
	presets = append(presets, [2]string{"custom", label("presets.custom")})
	for index, unit := range dateUnits {
		if selection.hasTime || index >= timeUnits {
			units = append(units, [2]string{unit.name, label("unit_labels." + unit.name)})
		}
	}
	relative := State("mode").Is("relative")

	return []Component{
		field(fields.QueryBuilderField{Name: "mode", Label: label("form.mode.label"), Default: "absolute", Options: [][2]string{
			{"absolute", label("form.mode.options.absolute")}, {"relative", label("form.mode.options.relative")},
		}}),
		field(fields.QueryBuilderField{Name: "date", Label: label("form.date.label"), Time: selection.hasTime, Timezone: selection.timezone, Hidden: relative, Required: true}),
		field(fields.QueryBuilderField{Name: "preset", Label: label("form.preset.label"), Options: presets, Default: "past_month", Hidden: relative.Not(), Required: true}),
		NewGrid().Schema([]Component{
			field(fields.QueryBuilderField{Name: "tense", Label: label("form.tense.label"), Default: "past", Required: true, ColumnSpanFull: true, Options: [][2]string{
				{"past", label("form.tense.options.past")}, {"future", label("form.tense.options.future")},
			}}),
			NewTextInput("relative_value").Label(label("form.relative_value.label")).Integer().MinValue(1).Default("1").Required(true),
			field(fields.QueryBuilderField{Name: "relative_unit", Label: label("form.relative_unit.label"), Options: units, Default: "day", Required: true}),
		}).Hidden(relative.Not().Or(State("preset").IsNot("custom"))),
	}, nil
}

func (d dateOperator) validate(ctx context.Context, constraint *Constraint, settings map[string]any) (string, string, error) {
	if d == "isMonth" {
		return "", "", nil
	}
	selection, err := d.selection(ctx, constraint, settings)
	if err != nil {
		return "", "", err
	}
	point, _, err := selection.point(ctx)
	if err != nil || point.Year() >= 1 && point.Year() <= 9999 {
		return "", "", err
	}
	field := "preset"
	switch {
	case settings["mode"] != "relative":
		field = "date"
	case settings["preset"] == "custom":
		field = "relative_value"
	}

	return field, localization.Get(ctx, "filament-query-builder::validation.date.range"), nil
}

func (d dateOperator) summary(ctx context.Context, constraint *Constraint, rule Rule, attribute string) (string, []any, error) {
	if d == "isMonth" {
		month, err := dateSelection{settings: rule.Settings}.number("month")

		return attribute, []any{"month", monthLabel(ctx, time.Month(month))}, err
	}
	selection, err := d.selection(ctx, constraint, rule.Settings)
	if err != nil {
		return "", nil, err
	}
	point, instant, err := selection.point(ctx)
	if err != nil {
		return "", nil, err
	}
	if d == "isYear" {
		return attribute, []any{"year", strconv.Itoa(point.Year())}, nil
	}

	return attribute, []any{"date", selection.format(ctx, point, instant)}, nil
}

func (d dateOperator) describe(ctx context.Context, constraint *Constraint, rule Rule) (map[string]any, error) {
	if d == "isMonth" {
		month, err := dateSelection{settings: rule.Settings}.number("month")

		return map[string]any{"month": month}, err
	}
	selection, err := d.selection(ctx, constraint, rule.Settings)
	if err != nil {
		return nil, err
	}
	from, until, err := selection.bounds(ctx)
	if err != nil {
		return nil, err
	}
	text := func(bound *time.Time) any {
		switch {
		case bound == nil:
			return nil
		case selection.hasTime:
			return bound.UTC().Format("2006-01-02T15:04:05-07:00")
		default:
			return bound.Format(time.DateOnly)
		}
	}

	return map[string]any{"range": map[string]any{"from": text(from), "until": text(until)}}, nil
}

func (d dateOperator) condition(ctx context.Context, constraint *Constraint, rule Rule) (func(*db.Query) *db.Query, error) {
	column := rule.Column
	if d == "isMonth" {
		month, err := dateSelection{settings: rule.Settings}.number("month")
		operator := "="
		if rule.IsInverse {
			operator = "!="
		}

		return func(branch *db.Query) *db.Query { return branch.WhereMonth(column, operator, month) }, err
	}
	selection, err := d.selection(ctx, constraint, rule.Settings)
	if err != nil {
		return nil, err
	}
	start, end, err := selection.bounds(ctx)
	if err != nil {
		return nil, err
	}
	value := func(bound *time.Time) any {
		if bound == nil {
			return nil
		}
		if selection.hasTime {
			return *bound
		}

		return bound.Format(time.DateOnly)
	}
	from, until := value(start), value(end)

	return func(branch *db.Query) *db.Query {
		switch {
		case rule.IsInverse && from != nil && until != nil:
			return branch.Where(column, "<", from).OrWhere(column, ">=", until)
		case rule.IsInverse && from != nil:
			return branch.Where(column, "<", from)
		case rule.IsInverse && until != nil:
			return branch.Where(column, ">=", until)
		case rule.IsInverse:
			// The range covers every date, so its opposite matches nothing.
			return branch.WhereRaw("0 = 1")
		case from != nil && until != nil:
			return branch.Where(column, ">=", from).Where(column, "<", until)
		case from != nil:
			return branch.Where(column, ">=", from)
		case until != nil:
			return branch.Where(column, "<", until)
		default:
			return branch.WhereNotNull(column)
		}
	}, nil
}

package forms

import (
	"cmp"
	"fmt"
	"regexp"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/dates"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/date"
	"go.laravel.com/lang"
)

type dateTimeState struct {
	hasDate, hasTime, seconds, isRange bool
	layout, storage                    string
	zone                               *time.Location
	today                              date.Date
}

const (
	calendarPattern = `\d{4}-\d{2}-\d{2}`
	clockPattern    = `\d{2}:\d{2}(:\d{2}(\.\d{1,3})?)?`
)

var (
	browserDate     = regexp.MustCompile(`^` + calendarPattern + `$`)
	browserClock    = regexp.MustCompile(`^` + clockPattern + `$`)
	browserDateTime = regexp.MustCompile(`^(` + calendarPattern + `)T(` + clockPattern + `)([+-]\d{2}:\d{2})?$`)
	fractionLayout  = regexp.MustCompile(`[.,](0+|9+)([^0-9]|$)`)
)

// FilledState interprets the form's loaded values and defaults in the storage zone.
func (p *picker[Self]) FilledState(ctx *filament.Context, value any) (any, error) {
	return p.browserValue(ctx, value, true)
}

// BrowserState keeps edits and old hook values in the display zone, including gaps awaiting validation.
func (p *picker[Self]) BrowserState(ctx *filament.Context, value any) (any, error) {
	return p.browserValue(ctx, value, false)
}

// SubmittedState treats an empty input as null. A range must be an object or null.
func (p *picker[Self]) SubmittedState(_ *filament.Context, value any) (any, error) {
	if p.period == nil && value == "" {
		return nil, nil
	}

	return value, nil
}

// SubmitValue converts validated values to the storage layout before SubmitUsing.
func (p *picker[Self]) SubmitValue(ctx *filament.Context, value any) (any, error) {
	if value == nil {
		return nil, nil
	}
	state, err := p.state(ctx)
	if err != nil {
		return nil, err
	}
	start, end, ok := state.selection(value)
	if !ok {
		return nil, nil
	}
	if state.isRange {
		return map[string]any{"start": start.Format(state.storage), "end": end.Format(state.storage)}, nil
	}

	return start.UTC().Format(state.storage), nil
}

func (p *picker[Self]) state(ctx *filament.Context) (dateTimeState, error) {
	state := dateTimeState{isRange: p.period != nil, zone: time.UTC}
	var err error
	state.hasDate, err = p.hasDate.Resolve(ctx)
	if err != nil {
		return state, err
	}
	state.hasTime, err = p.hasTime.Resolve(ctx)
	if err != nil {
		return state, err
	}
	if !state.hasDate && !state.hasTime {
		return state, errEmptyPicker
	}
	state.seconds, err = p.seconds.Resolve(ctx)
	if err != nil {
		return state, err
	}
	if state.hasDate {
		state.layout = time.DateOnly
	}
	if state.hasTime {
		zone, err := p.timezone.Resolve(ctx)
		if err != nil {
			return state, err
		}
		state.zone, err = time.LoadLocation(cmp.Or(zone, "UTC"))
		if err != nil {
			return state, fmt.Errorf("filament: picker time zone: %w", err)
		}
		if state.hasDate {
			state.layout += "T"
		} else {
			state.today = date.TodayIn(ctx, time.UTC)
		}
		state.layout += "15:04"
		if state.seconds {
			state.layout += ":05"
		}
	}
	layout, err := p.format.Resolve(ctx)
	state.storage = cmp.Or(layout, strings.ReplaceAll(state.layout, "T", " "))
	if !state.hasTime && !strings.Contains(state.storage, "06") {
		state.today = date.TodayIn(ctx, time.UTC)
	}

	return state, err
}

func (p *picker[Self]) browserValue(ctx *filament.Context, value any, fromFill bool) (any, error) {
	if value == nil {
		return nil, nil
	}
	state, err := p.state(ctx)
	if err != nil {
		return nil, err
	}
	convert := func(value any) any {
		text, ok := value.(string)
		if fromFill || !ok {
			return state.fill(value)
		}
		if state.browserShape(text) {
			return text
		}
		// A live change can hide or restore part of an already local date-time.
		if state.hasDate && state.hasTime {
			if browserClock.MatchString(text) {
				return date.TodayIn(ctx, state.zone).String() + "T" + text
			}
			if browserDate.MatchString(text) {
				if state.seconds {
					return text + "T00:00:00"
				}

				return text + "T00:00"
			}
		} else if parts := browserDateTime.FindStringSubmatch(text); parts != nil {
			if state.hasDate {
				return parts[1]
			}

			return parts[2]
		}

		return state.fill(value)
	}
	if !state.isRange {
		return convert(value), nil
	}
	pair, ok := value.(map[string]any)
	if !ok || len(pair) != 2 {
		return nil, nil
	}
	converted := map[string]any{"start": convert(pair["start"]), "end": convert(pair["end"])}
	if _, _, ok := state.selection(converted); !ok {
		return nil, nil
	}

	return converted, nil
}

func (s dateTimeState) fill(value any) any {
	moment, ok := s.read(value, s.storage)
	if !ok {
		return nil
	}
	moment = moment.In(s.zone)
	if moment.Year() < 1 || moment.Year() > 9999 {
		return nil
	}
	if !s.hasTime {
		return moment.Format(time.DateOnly)
	}

	// Go also parses fractions for whole-second layouts. Don't fill a value
	// that the native one-second step would reject on an unchanged submit.
	if moment.Nanosecond() != 0 && !fractionLayout.MatchString(s.storage) {
		moment = moment.Truncate(time.Second)
	}
	layout := s.layout
	milliseconds := moment.Nanosecond() / int(time.Millisecond)
	if !s.seconds && (moment.Second() != 0 || milliseconds != 0) {
		layout += ":05"
	}
	if milliseconds != 0 {
		layout += ".000"
	}
	local := moment.Format(layout)
	if s.hasDate {
		// Only a later occurrence in a fold needs an offset to round-trip.
		earlier, ok := s.parse(local)
		if ok && !earlier.Equal(moment.Truncate(time.Millisecond)) {
			local += moment.Format("-07:00")
		}
	}

	return local
}

func (s dateTimeState) read(value any, layout string) (time.Time, bool) {
	text, ok := value.(string)
	if !ok {
		return dates.Parse(value)
	}
	if text == "" {
		return time.Time{}, false
	}
	// A yearless calendar layout such as "01-02" uses the current UTC year,
	// not the year zero that time.Parse supplies for a missing year.
	if !s.hasTime && !s.today.IsZero() && layout == s.storage {
		if moment, err := time.Parse(time.DateOnly+" "+layout, s.today.String()+" "+text); err == nil {
			return moment, true
		}
	}
	for _, candidate := range []string{layout, time.RFC3339Nano, time.DateTime, time.DateOnly, "2006-01-02 15:04", "2006-01-02T15:04:05", "2006-01-02T15:04", "2006-01-02T15:04Z07:00", time.TimeOnly, "15:04", "15:04:05Z07:00", "15:04Z07:00"} {
		moment, err := time.Parse(candidate, text)
		if err != nil {
			continue
		}
		if moment.Year() == 0 && !s.hasDate {
			moment = time.Date(s.today.Year, s.today.Month, s.today.Day, moment.Hour(), moment.Minute(), moment.Second(), moment.Nanosecond(), moment.Location())
		}

		return moment, moment.Year() > 0
	}

	return time.Time{}, false
}

func (s dateTimeState) browserShape(value string) bool {
	if s.hasDate && strings.HasPrefix(value, "0000-") {
		return false
	}
	switch {
	case !s.hasTime:
		return browserDate.MatchString(value)
	case !s.hasDate:
		return browserClock.MatchString(value)
	default:
		return browserDateTime.MatchString(value)
	}
}

func (s dateTimeState) selection(value any) (time.Time, time.Time, bool) {
	if !s.isRange {
		moment, ok := s.parse(value)

		return moment, moment, ok
	}
	pair, ok := value.(map[string]any)
	if !ok || len(pair) != 2 {
		return time.Time{}, time.Time{}, false
	}
	start, startOK := s.parse(pair["start"])
	end, endOK := s.parse(pair["end"])

	return start, end, startOK && endOK && !start.After(end)
}

func (s dateTimeState) parse(value any) (time.Time, bool) {
	text, ok := value.(string)
	if !ok || !s.browserShape(text) {
		return time.Time{}, false
	}
	if !s.hasTime {
		day, err := date.Parse(text)

		return day.In(time.UTC), err == nil
	}
	if !s.hasDate {
		text = s.today.String() + "T" + text
	}
	offset := ""
	if last := len(text) - 6; text[last] == '+' || text[last] == '-' {
		text, offset = text[:last], text[last:]
	}
	layout := "2006-01-02T15:04"
	if len(text) > len(layout) {
		layout += ":05"
	}
	wall, err := time.Parse(layout, text)
	if err != nil || wall.Year() < 1 {
		return time.Time{}, false
	}
	for _, instant := range s.instants(wall) {
		if offset == "" || instant.Format("-07:00") == offset {
			return instant, true
		}
	}

	return time.Time{}, false
}

func (s dateTimeState) instants(wall time.Time) []time.Time {
	// Walk the zone intervals in order. A skipped wall time has no matching
	// offset. A repeated time has two, and new input takes the earlier one.
	var instants []time.Time
	until := wall.Add(24 * time.Hour)
	for cursor := wall.Add(-24 * time.Hour).In(s.zone); !cursor.After(until); {
		_, seconds := cursor.Zone()
		_, next := cursor.ZoneBounds()
		instant := wall.Add(-time.Duration(seconds) * time.Second).In(s.zone)
		// Adjacent intervals can have different names but the same offset.
		if !instant.Before(cursor) && (next.IsZero() || instant.Before(next)) {
			instants = append(instants, instant)
		}
		if next.IsZero() || !next.After(cursor) {
			break
		}
		cursor = next
	}

	return instants
}

func (p *picker[Self]) displayText(ctx *filament.Context, state dateTimeState, value any, locale string) (any, error) {
	start, end, ok := state.selection(value)
	if !ok {
		return nil, nil
	}
	layout, err := p.displayFormat.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if layout == "" {
		fallback := p.dateDisplay
		switch {
		case state.hasTime && state.hasDate && state.seconds:
			fallback = p.dateTimeSecondsDisplay
		case state.hasTime && state.hasDate:
			fallback = p.dateTimeDisplay
		case state.hasTime && state.seconds:
			fallback = p.timeSecondsDisplay
		case state.hasTime:
			fallback = p.timeDisplay
		}
		layout, err = fallback.Resolve(ctx)
		if err != nil {
			return nil, err
		}
	}
	localized := lang.WithLocale(ctx, locale)
	text := localization.FormatDate(localized, start, layout)
	if state.isRange {
		text += " – " + localization.FormatDate(localized, end, layout)
	}

	return text, nil
}

func pickerDateProp[V pickerDate](value V, layout string) filament.Prop[string] {
	switch value := any(value).(type) {
	case date.Date:
		return filament.NewProp[string](value.String())
	case time.Time:
		return filament.NewProp[string](value.Format(layout))
	case func(*filament.Context) (date.Date, error):
		return filament.NewProp[string](func(ctx *filament.Context) (string, error) {
			day, err := value(ctx)

			return day.String(), err
		})
	case func(*filament.Context) (time.Time, error):
		return filament.NewProp[string](func(ctx *filament.Context) (string, error) {
			moment, err := value(ctx)

			return moment.Format(layout), err
		})
	default:
		return filament.NewProp[string](value)
	}
}

func calendarDates[T date.Date | time.Time](values []T) []string {
	days := make([]string, len(values))
	for index, value := range values {
		switch value := any(value).(type) {
		case date.Date:
			days[index] = value.String()
		case time.Time:
			days[index] = value.Format(time.DateOnly)
		}
	}

	return days
}

func calendarDatesUsing[T date.Date | time.Time](load func(*filament.Context) ([]T, error)) filament.Prop[[]string] {
	return filament.NewProp[[]string](func(ctx *filament.Context) ([]string, error) {
		values, err := load(ctx)

		return calendarDates(values), err
	})
}

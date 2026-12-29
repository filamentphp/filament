// Package dates formats dates and relative times for display.
package dates

import (
	"cmp"
	"context"
	"encoding/json"
	"fmt"
	"math"
	"reflect"
	"strconv"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/date"
	"go.laravel.com/lang"
)

// Kind selects an absolute layout or a relative time.
type Kind int

// Text and tooltips support the same four formats.
const (
	Date Kind = iota
	DateTime
	Time
	Since
)

// Formats holds independent Go layouts. Empty layouts use the defaults.
type Formats struct {
	Date, DateTime, Time filament.Prop[string]
}

// Parse reads a time, a Unix timestamp or text, which is UTC unless it has an offset.
func Parse(state any) (time.Time, bool) {
	switch value := state.(type) {
	case time.Time:
		return value, true
	case string:
		for _, layout := range []string{time.DateTime, time.DateOnly, time.RFC3339Nano} {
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

// Format displays moment in its own time zone and the request's language.
func (f Formats) Format(ctx *filament.Context, moment time.Time, kind Kind) (string, error) {
	setting, fallback := f.Date, "Jan 2, 2006"
	switch kind {
	case DateTime:
		setting, fallback = f.DateTime, "Jan 2, 2006 15:04:05"
	case Time:
		setting, fallback = f.Time, "15:04:05"
	case Since:
		return since(ctx, moment, date.Now(ctx).In(moment.Location())), nil
	}
	layout, err := setting.Resolve(ctx)
	if err != nil {
		return "", err
	}

	return Format(ctx, moment, cmp.Or(layout, fallback)), nil
}

func english(ctx context.Context) bool {
	tag := lang.Locale(ctx)
	if end := strings.IndexAny(tag, "-_"); end >= 0 {
		tag = tag[:end]
	}

	return strings.EqualFold(tag, "en")
}

// Format translates the names in a Go layout, keeping moment's time zone.
func Format(ctx context.Context, moment time.Time, layout string) string {
	if english(ctx) {
		return moment.Format(layout)
	}

	// Split the layout, not the formatted text: a literal or zone abbreviation
	// can look like a name, and a translated name can itself contain Go tokens.
	var result []byte
	start := 0
	for index := range layout {
		if index < start {
			continue
		}
		token, field := nameToken(moment, layout[index:])
		if token == "" {
			continue
		}
		result = moment.AppendFormat(result, layout[start:index])
		start = index + len(token)
		if field == "" {
			result = append(result, token...)

			continue
		}
		if token == "January" || token == "Jan" {
			// Use the grammatical form after a day of the month, but not a day of the year.
			prefix := strings.TrimRight(layout[:index], " \t\r\n")
			day := strings.TrimSuffix(prefix, ".")
			if len(prefix) == index || !strings.HasSuffix(day, "2") || strings.HasSuffix(day, "002") || strings.HasSuffix(day, "__2") {
				field = "standalone_" + field
			}
		}
		key := "filament::dates." + field
		name := lang.Get(ctx, key)
		if name == key {
			name = moment.Format(token)
		} else if token == "pm" {
			name = strings.ToLower(name)
		}
		result = append(result, name...)
	}

	return string(moment.AppendFormat(result, layout[start:]))
}

func nameToken(moment time.Time, layout string) (string, string) {
	for _, token := range []string{"January", "Monday", "Jan", "Mon", "PM", "pm"} {
		rest, found := strings.CutPrefix(layout, token)
		if !found {
			continue
		}
		// Go leaves Jan and Mon literal before a lowercase ASCII letter.
		if (token == "Jan" || token == "Mon") && len(rest) > 0 && rest[0] >= 'a' && rest[0] <= 'z' {
			return token, ""
		}

		switch token {
		case "January":
			return token, "months." + strconv.Itoa(int(moment.Month()))
		case "Jan":
			return token, "short_months." + strconv.Itoa(int(moment.Month()))
		case "Monday":
			return token, "days." + strings.ToLower(moment.Format("Mon"))
		case "Mon":
			return token, "short_days." + strings.ToLower(moment.Format("Mon"))
		default:
			return token, "periods." + moment.Format("pm")
		}
	}

	return "", ""
}

func since(ctx context.Context, moment, now time.Time) string {
	earlier, later := moment, now
	future := moment.After(now)
	if future {
		earlier, later = now, moment
	}

	months := date.DiffInMonths(earlier, later)
	days := date.DiffInDays(earlier, later)
	elapsed := later.Sub(earlier)
	count, unit := int(elapsed/time.Second), "second"
	for _, candidate := range []struct {
		count int
		unit  string
	}{
		{months / 12, "year"},
		{months, "month"},
		{days / 7, "week"},
		{days, "day"},
		{int(elapsed / time.Hour), "hour"},
		{int(elapsed / time.Minute), "minute"},
	} {
		if candidate.count > 0 {
			count, unit = candidate.count, candidate.unit

			break
		}
	}

	direction, suffix := "past", "ago"
	if future {
		direction, suffix = "future", "from now"
	}
	if !english(ctx) {
		key := "filament::dates." + direction + "." + unit
		if text := lang.Choice(ctx, count, key, key); text != key {
			// CLDR can place a word directly after the count, where Laravel would read it as part of `:count`.
			return strings.ReplaceAll(text, "{0}", strconv.Itoa(count))
		}
	}
	if count != 1 {
		unit += "s"
	}

	return fmt.Sprintf("%d %s %s", count, unit, suffix)
}

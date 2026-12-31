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
	"github.com/filamentphp/filament-laravel-go/internal/localization"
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

	return localization.FormatDate(ctx, moment, cmp.Or(layout, fallback)), nil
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
	if !localization.IsEnglish(ctx) {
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

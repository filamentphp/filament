package localization

import (
	"context"
	"strconv"
	"strings"
	"time"

	"go.laravel.com/lang"
)

// IsEnglish reports whether the request uses English, which needs no translated date names.
func IsEnglish(ctx context.Context) bool {
	tag := lang.Locale(ctx)
	if end := strings.IndexAny(tag, "-_"); end >= 0 {
		tag = tag[:end]
	}

	return strings.EqualFold(tag, "en")
}

// FormatDate translates the names in a Go layout, keeping moment's time zone.
func FormatDate(ctx context.Context, moment time.Time, layout string) string {
	if IsEnglish(ctx) {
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

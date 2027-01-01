package localization

import (
	"cmp"
	"context"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"go.laravel.com/lang"
)

// Choice translates a line whose wording depends on count and fills in its
// :count placeholder, keeping the package's English line when the application
// has no translation.
func Choice(ctx context.Context, key string, count int, pairs ...any) string {
	pairs = append(slices.Clip(pairs), "count", count)
	locale := lang.Locale(ctx)
	text := lang.Choice(ctx, count, key, key)
	if text == key {
		source, exists := english[key]
		if !exists {
			return key
		}
		text, locale = source, "en"
	}

	return Replace(Choose(text, count, locale), pairs...)
}

var choiceCondition = regexp.MustCompile(`^\s*[{\[]\s*([-?\d*,.]+)\s*[}\]]`)

// Choose picks the segment of a Laravel choice line, such as
// "{1} One record|[2,*] :count records", for count in locale. It matches
// ui/core/choice.ts: lang.Choice uses named plural categories rather than the
// explicit intervals and positional forms that Filament's catalogues use.
func Choose(line string, count int, locale string) string {
	forms := strings.Split(line, "|")
	number := float64(count)
	for _, form := range forms {
		match := choiceCondition.FindStringSubmatch(form)
		if match == nil {
			continue
		}
		from, to, interval := strings.Cut(match[1], ",")
		lower, lowerError := strconv.ParseFloat(cmp.Or(from, "0"), 64)
		matches := lowerError == nil && number == lower
		if interval {
			upper, upperError := strconv.ParseFloat(cmp.Or(to, "0"), 64)
			matches = (from == "*" || lowerError == nil && number >= lower) &&
				(to == "*" || upperError == nil && number <= upper)
		}
		if matches {
			return strings.TrimSpace(form[len(match[0]):])
		}
	}

	if separator := strings.IndexAny(locale, "-_"); separator >= 0 {
		locale = locale[:separator]
	}
	index := pluralIndex(locale, count)
	if index >= len(forms) {
		index = 0
	}

	return choiceCondition.ReplaceAllString(forms[index], "")
}

// Laravel's plural rules derive from the Zend Framework (new BSD license,
// https://framework.zend.com/license), Copyright 2005–2010 Zend Technologies USA Inc.
func pluralIndex(language string, count int) int {
	firstMatch := func(conditions ...bool) int {
		if index := slices.Index(conditions, true); index >= 0 {
			return index
		}

		return len(conditions)
	}
	if count < 0 {
		count = -count
	}
	last, pair := count%10, count%100
	switch language {
	case "be", "bs", "hr", "ru", "sr", "uk":
		return firstMatch(last == 1 && pair != 11, last >= 2 && last <= 4 && (pair < 10 || pair >= 20))
	case "cs", "sk":
		return firstMatch(count == 1, count >= 2 && count <= 4)
	case "ga":
		return firstMatch(count == 1, count == 2)
	case "lt":
		return firstMatch(last == 1 && pair != 11, last >= 2 && (pair < 10 || pair >= 20))
	case "sl":
		return firstMatch(pair == 1, pair == 2, pair == 3 || pair == 4)
	case "mk":
		return firstMatch(last == 1)
	case "mt":
		return firstMatch(count == 1, count == 0 || pair > 1 && pair < 11, pair > 10 && pair < 20)
	case "lv":
		return firstMatch(count == 0, last == 1 && pair != 11)
	case "pl":
		return firstMatch(count == 1, last >= 2 && last <= 4 && (pair < 12 || pair > 14))
	case "cy":
		return firstMatch(count == 1, count == 2, count == 8 || count == 11)
	case "ro":
		return firstMatch(count == 1, count == 0 || pair > 0 && pair < 20)
	case "ar":
		return firstMatch(count == 0, count == 1, count == 2, pair >= 3 && pair <= 10, pair >= 11)
	case "af", "bn", "bg", "ca", "da", "de", "el", "en", "eo", "es", "et", "eu", "fa", "fi", "fo", "fur", "fy",
		"gl", "gu", "ha", "he", "hu", "is", "it", "ku", "lb", "ml", "mn", "mr", "nah", "nb", "ne", "nl", "nn",
		"no", "om", "or", "pa", "pap", "ps", "pt", "so", "sq", "sv", "sw", "ta", "te", "tk", "ur", "zu":
		return firstMatch(count == 1)
	case "am", "bh", "fil", "fr", "gun", "hi", "hy", "ln", "mg", "nso", "ti", "wa", "xbr":
		return firstMatch(count <= 1)
	default:
		return 0
	}
}

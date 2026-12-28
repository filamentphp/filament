package fields

import (
	"cmp"
	"context"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

// TextLengths shares the length rules without importing filament from its own dependency.
type TextLengths[C any, P interface {
	Resolve(*C) (int, error)
	Value() (int, bool)
}] struct {
	Exact P
	Min   P
	Max   P
}

// JSONSchema describes fixed text lengths. Empty optional text is submitted as null.
func (l *TextLengths[C, P]) JSONSchema(required bool) map[string]any {
	fixedLength := func(setting P) int {
		if length, fixed := setting.Value(); fixed && length > 0 {
			return length
		}

		return 0
	}

	schema := map[string]any{"type": "string"}
	length := fixedLength(l.Exact)
	if required {
		schema["minLength"] = cmp.Or(length, fixedLength(l.Min), 1)
	}
	if maxLength := cmp.Or(length, fixedLength(l.Max)); maxLength > 0 {
		schema["maxLength"] = maxLength
	}

	return schema
}

// Validate checks the exact length first. A signed or fractional number has no digit count.
func (l *TextLengths[C, P]) Validate(ctx *C, message func(string, string) string, count int, counted, isNumber bool) (string, error) {
	request, _ := any(ctx).(context.Context)
	length, err := l.Exact.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if length > 0 {
		if counted && count == length {
			return "", nil
		}

		if isNumber {
			return strings.ReplaceAll(message("digits", localization.Get(request, "The :attribute field must be :digits digits.")), ":digits", strconv.Itoa(length)), nil
		}

		return strings.ReplaceAll(message("size", localization.Get(request, "The :attribute field must be :size characters.")), ":size", strconv.Itoa(length)), nil
	}

	maximum, err := l.Max.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if maximum > 0 && (!counted || count > maximum) {
		if isNumber {
			return strings.ReplaceAll(message("max_digits", localization.Get(request, "The :attribute field must not have more than :max digits.")), ":max", strconv.Itoa(maximum)), nil
		}

		return strings.ReplaceAll(message("max", localization.Get(request, "The :attribute field must not be greater than :max characters.")), ":max", strconv.Itoa(maximum)), nil
	}

	minimum, err := l.Min.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if minimum > 0 && (!counted || count < minimum) {
		if isNumber {
			return strings.ReplaceAll(message("min_digits", localization.Get(request, "The :attribute field must have at least :min digits.")), ":min", strconv.Itoa(minimum)), nil
		}

		return strings.ReplaceAll(message("min", localization.Get(request, "The :attribute field must be at least :min characters.")), ":min", strconv.Itoa(minimum)), nil
	}

	return "", nil
}

package keys

import (
	"context"
	"reflect"
	"strings"

	"go.laravel.com/str"
)

// Label uses the stored key as a fallback: Go does not retain constant names.
func Label(ctx context.Context, value any) string {
	var label string
	switch value := value.(type) {
	case interface{ LabelContext(context.Context) string }:
		label = value.LabelContext(ctx)
	case interface{ Label() string }:
		label = value.Label()
	}
	if strings.TrimSpace(label) != "" {
		return label
	}

	return FallbackLabel(value)
}

// FallbackLabel makes string keys readable without calling a String method.
func FallbackLabel(value any) string {
	key := reflect.ValueOf(value)
	if key.Kind() == reflect.String {
		return str.UpperFirst(strings.ToLower(str.Headline(key.String())))
	}

	return String(key)
}

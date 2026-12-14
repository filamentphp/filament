// Package wire converts shared component settings and validates browser input.
package wire

import (
	"bytes"
	"encoding/json"
	"errors"
	"unicode/utf8"

	"go.laravel.com/validation"
	"go.laravel.com/web"
)

// MaxSafeInteger is the largest integer the browser holds exactly, 2^53 - 1.
const MaxSafeInteger = 9007199254740991.0

// TextOrNull sends unset text props as null.
func TextOrNull(text string) any {
	if text == "" {
		return nil
	}

	return text
}

// InvalidArguments is the 422 for a method's arguments that don't fit it.
func InvalidArguments(path, message string) error {
	var invalid validation.Errors
	invalid.Add(path, message)

	return &web.InputError{Fields: invalid}
}

// Normalize returns value as JSON decodes it, with numbers as `json.Number`,
// so a number a hook sets compares with the text the browser sends.
// Already decoded input skips the JSON round trip.
func Normalize(value any) (any, error) {
	if normalized(value) {
		return value, nil
	}

	wrapped, err := Object(map[string]any{"value": value})
	if err != nil {
		return nil, err
	}

	return wrapped["value"], nil
}

// normalized reports whether value is already as JSON decodes it with
// numbers as `json.Number`: nil, a bool, a json.Number, valid UTF-8 text, or
// a list or an object of those, nested no deeper than JSON input may be.
func normalized(value any) bool {
	return normalizedWithin(value, maxNormalizedDepth)
}

// maxNormalizedDepth is deeper than the request body may nest, so a value a
// hook set that nests further, such as one that holds itself, makes the JSON
// round trip, which reports it.
const maxNormalizedDepth = 100

func normalizedWithin(value any, depth int) bool {
	if depth == 0 {
		return false
	}

	switch value := value.(type) {
	case nil, bool, json.Number:
		return true
	case string:
		return utf8.ValidString(value)
	case []any:
		for _, item := range value {
			if !normalizedWithin(item, depth-1) {
				return false
			}
		}

		return true
	case map[string]any:
		for key, item := range value {
			if !utf8.ValidString(key) || !normalizedWithin(item, depth-1) {
				return false
			}
		}

		return true
	}

	return false
}

// ErrNotAnObject indicates a non-null JSON scalar or list instead of an object.
var ErrNotAnObject = errors.New("the value isn't a JSON object")

// Object returns value as it encodes to a JSON object, with numbers as
// `json.Number`, so large IDs keep their digits. null returns nil.
func Object(value any) (map[string]any, error) {
	raw, err := json.Marshal(value)
	if err != nil {
		return nil, err
	}

	decoder := json.NewDecoder(bytes.NewReader(raw))
	decoder.UseNumber()

	var decoded any
	if err := decoder.Decode(&decoded); err != nil {
		return nil, err
	}

	switch decoded := decoded.(type) {
	case map[string]any:
		return decoded, nil
	case nil:
		return nil, nil
	default:
		return nil, ErrNotAnObject
	}
}

// Package wire converts shared component settings and validates browser input.
package wire

import (
	"bytes"
	"encoding"
	"encoding/json"
	"errors"
	"reflect"
	"strconv"
	"strings"
	"unicode/utf8"

	"go.laravel.com/validation"
	"go.laravel.com/web"
)

// MaxSafeInteger is the largest integer the browser holds exactly, 2^53 - 1.
const MaxSafeInteger = 9007199254740991.0

// JSONColumn reports whether t is a model's go.laravel.com/db JSON column
// type, which holds its value in V.
func JSONColumn(t reflect.Type) bool {
	return t.Kind() == reflect.Struct && t.PkgPath() == "go.laravel.com/db" && strings.HasPrefix(t.Name(), "JSON[")
}

// TextOrNull sends unset text props as null.
func TextOrNull(text string) any {
	if text == "" {
		return nil
	}

	return text
}

// BrowserNumber sends integers the browser would round as text, and any other
// value as it is.
func BrowserNumber(value any) any {
	if number, ok := value.(json.Number); ok {
		if integer, err := number.Int64(); (err == nil && (integer > MaxSafeInteger || integer < -MaxSafeInteger)) || errors.Is(err, strconv.ErrRange) {
			return number.String()
		}
	}

	return value
}

// PositiveOrNull sends nonpositive limits as null.
func PositiveOrNull(number int) any {
	if number <= 0 {
		return nil
	}

	return number
}

// Truthy reads a filled value as a condition: zero, empty text and "0" are false.
func Truthy(value any) bool {
	if number, ok := value.(json.Number); ok {
		parsed, _ := number.Float64()

		return parsed != 0
	}

	return value != "0" && !reflect.ValueOf(value).IsZero()
}

// TextOf returns a filled number or bool as text and any other value as it is.
func TextOf(value any) any {
	switch value := value.(type) {
	case json.Number:
		return value.String()
	case bool:
		return strconv.FormatBool(value)
	}

	return value
}

// RequestError distinguishes a malformed request from correctable action input.
type RequestError struct{ *web.InputError }

// Unwrap keeps Laravel's standard validation response for malformed requests.
func (e *RequestError) Unwrap() error { return e.InputError }

// InvalidArguments is the 422 for a method's arguments that don't fit it.
func InvalidArguments(path, message string) error {
	var invalid validation.Errors
	invalid.Add(path, message)

	return &RequestError{&web.InputError{Fields: invalid}}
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

// ItemCount counts JSON rows without walking ordinary lists or objects.
// A pointer or custom marshaler can represent a list regardless of its Go type.
func ItemCount(value any) (int, error) {
	rows := reflect.ValueOf(value)
	for depth := 0; rows.IsValid() && depth < maxNormalizedDepth; depth++ {
		if rows.Type().Implements(reflect.TypeFor[json.Marshaler]()) || rows.Type().Implements(reflect.TypeFor[encoding.TextMarshaler]()) {
			break
		}
		switch rows.Kind() {
		case reflect.Pointer, reflect.Interface:
			rows = rows.Elem()
			continue
		case reflect.Array, reflect.Map:
			return rows.Len(), nil
		case reflect.Slice:
			// JSON encodes byte slices as strings.
			if rows.Type().Elem().Kind() != reflect.Uint8 {
				return rows.Len(), nil
			}
		}

		break
	}

	decoded, err := Normalize(value)
	if err != nil {
		return 0, err
	}
	switch rows := decoded.(type) {
	case []any:
		return len(rows), nil
	case map[string]any:
		return len(rows), nil
	}

	return 0, nil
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

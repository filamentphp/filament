// Package keys matches typed database keys to their string representations.
package keys

import (
	"encoding"
	"errors"
	"fmt"
	"reflect"
	"strconv"
)

type textKey interface {
	encoding.TextMarshaler
	encoding.TextUnmarshaler
}

// Model formats a model key for a round trip through Laravel's Find.
func Model(value any) (string, error) {
	return model(value, true)
}

// Identity requires a database key encoding, never a display label.
func Identity(value any) (string, error) {
	return model(value, false)
}

func model(value any, allowDisplay bool) (string, error) {
	key := reflect.Indirect(reflect.ValueOf(value))
	if !key.IsValid() {
		return "", errors.New("filament: expected a non-nil model key")
	}
	if reflect.PointerTo(key.Type()).Implements(reflect.TypeFor[textKey]()) {
		// Match Laravel's preference for UnmarshalText over the underlying scalar.
		pointer := reflect.New(key.Type())
		pointer.Elem().Set(key)
		text, err := pointer.Interface().(textKey).MarshalText()

		return string(text), err
	}
	if IsScalar(key.Kind()) {
		return String(key), nil
	}
	if !allowDisplay {
		return "", errors.New("filament: model identity requires a string, integer or text-marshaled primary key")
	}

	// Use Laravel's route formatting for non-scalar keys such as UUIDs.
	return fmt.Sprint(value), nil
}

// IsScalar reports whether a key is a string or integer, including named types.
func IsScalar(kind reflect.Kind) bool {
	return kind == reflect.String || kind >= reflect.Int && kind <= reflect.Uint64
}

// String formats a string, boolean or integer key without invoking a String method
// that might return a display label instead of the database value.
func String(key reflect.Value) string {
	switch key.Kind() {
	case reflect.Bool:
		return strconv.FormatBool(key.Bool())
	case reflect.String:
		return key.String()
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return strconv.FormatInt(key.Int(), 10)
	default:
		return strconv.FormatUint(key.Uint(), 10)
	}
}

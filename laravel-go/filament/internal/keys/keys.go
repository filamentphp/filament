// Package keys matches typed database keys to their string representations.
package keys

import (
	"reflect"
	"strconv"
)

// IsScalar reports whether a key is a string or integer, including named types.
func IsScalar(kind reflect.Kind) bool {
	return kind == reflect.String || kind >= reflect.Int && kind <= reflect.Uint64
}

// String formats a string or integer key without invoking a String method
// that might return a display label instead of the database value.
func String(key reflect.Value) string {
	switch key.Kind() {
	case reflect.String:
		return key.String()
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return strconv.FormatInt(key.Int(), 10)
	default:
		return strconv.FormatUint(key.Uint(), 10)
	}
}

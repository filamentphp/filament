package filament

import (
	"cmp"
	"encoding/json"
	"math/big"
	"reflect"
	"regexp"
	"strings"
	"time"

	"go.laravel.com/db"
)

// approvalValues reads the named columns of a model as JSON values.
func approvalValues(record any, names []string) map[string]any {
	value := reflect.Indirect(reflect.ValueOf(record))
	values := make(map[string]any, len(names))
	for _, name := range names {
		values[name] = nil
	}
	for _, field := range db.Fields(value.Type()) {
		if _, wanted := values[field.Column]; !wanted {
			continue
		}
		column := value.FieldByIndex(field.Index).Interface()
		switch typed := column.(type) {
		case time.Time:
			column = typed.Format(time.RFC3339)
		case *time.Time:
			if typed != nil {
				column = typed.Format(time.RFC3339)
			}
		}
		values[field.Column] = column
	}

	return values
}

// looselyEqual compares numeric form input to saved numbers, but preserves
// significant digits in text such as product codes. Integers and
// decimal strings compare exactly, so large integers that differ by one stay
// different. A float compares at its own precision, so "79.99" equals 79.99.
func looselyEqual(submitted, saved any, numeric bool) bool {
	if fingerprint(submitted) == fingerprint(saved) {
		return true
	}
	if text, ok := saved.(string); ok && (!numeric || text == "") {
		return submitted == nil && text == ""
	}
	left, right := approvalNumber(submitted), approvalNumber(saved)
	if left.exact == nil || right.exact == nil {
		return submitted == "" && saved == nil
	}
	switch min(cmp.Or(left.bits, 64), cmp.Or(right.bits, 64)) {
	case 32:
		leftFloat, _ := left.exact.Float32()
		rightFloat, _ := right.exact.Float32()

		return leftFloat == rightFloat
	case 64:
		if left.bits == 0 && right.bits == 0 {
			return left.exact.Cmp(right.exact) == 0
		}
		leftFloat, _ := left.exact.Float64()
		rightFloat, _ := right.exact.Float64()

		return leftFloat == rightFloat
	}

	return false
}

// An approvalNumeric is the exact value of a number or numeric string, and the
// float's size in bits, or 0 when the value isn't a float.
type approvalNumeric struct {
	exact *big.Rat
	bits  int
}

// decimalNumber matches the decimal strings PHP treats as numeric, with an
// exponent short enough to keep the exact value small.
var decimalNumber = regexp.MustCompile(`^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]{1,3})?$`)

// approvalNumber returns the value of a number or numeric string, or no value.
func approvalNumber(value any) approvalNumeric {
	switch typed := value.(type) {
	case string:
		return approvalNumeric{exact: decimalNumberOf(strings.TrimSpace(typed))}
	case json.Number:
		return approvalNumeric{exact: decimalNumberOf(typed.String())}
	}
	reflected := reflect.ValueOf(value)
	switch reflected.Kind() {
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return approvalNumeric{exact: new(big.Rat).SetInt64(reflected.Int())}
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64:
		return approvalNumeric{exact: new(big.Rat).SetUint64(reflected.Uint())}
	case reflect.Float32, reflect.Float64:
		// SetFloat64 returns nil for NaN and infinities.
		return approvalNumeric{exact: new(big.Rat).SetFloat64(reflected.Float()), bits: reflected.Type().Bits()}
	}

	return approvalNumeric{}
}

func decimalNumberOf(text string) *big.Rat {
	if !decimalNumber.MatchString(text) {
		return nil
	}
	number, ok := new(big.Rat).SetString(text)
	if !ok {
		return nil
	}

	return number
}

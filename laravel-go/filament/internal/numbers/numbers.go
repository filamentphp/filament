package numbers

import (
	"cmp"
	"encoding/json"
	"fmt"
	"math/big"
	"reflect"
	"regexp"
	"strconv"
	"strings"
	"time"

	"go.laravel.com/numeric"
)

// numericText matches the strings PHP's `is_numeric()` accepts in decimal notation.
var numericText = regexp.MustCompile(`^\s*[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?\s*$`)

// Setting is a component setting that resolves for a request, such as a filament.Prop.
type Setting[C, T any] interface {
	Resolve(ctx C) (T, error)
}

// Numeric holds the settings of a number format. A nil setting is unset.
type Numeric[C any] struct {
	Locale             Setting[C, string]
	DecimalPlaces      Setting[C, int]
	MaxDecimalPlaces   Setting[C, int]
	DecimalSeparator   Setting[C, string]
	ThousandsSeparator Setting[C, string]
}

// Money holds the settings of a money format. A nil setting is unset.
type Money[C any] struct {
	Currency      Setting[C, string]
	DivideBy      Setting[C, int]
	Locale        Setting[C, string]
	DecimalPlaces Setting[C, int]
}

// Format formats a number, or numeric text, in English with commas between
// thousands and up to three decimal places, or as a [Localized] number.
// Other values stay unchanged.
func (n Numeric[C]) Format(ctx C, state any) (any, error) {
	value, ok := Parse(state)
	if !ok {
		return state, nil
	}
	maxDecimalPlaces, err := resolve(ctx, n.MaxDecimalPlaces)
	if err != nil {
		return "", err
	}
	decimalPlaces, err := resolve(ctx, n.DecimalPlaces)
	if err != nil {
		return "", err
	}
	decimalSeparator, err := resolve(ctx, n.DecimalSeparator)
	if err != nil {
		return "", err
	}
	thousandsSeparator, err := resolve(ctx, n.ThousandsSeparator)
	if err != nil {
		return "", err
	}

	minimum, maximum := 0, 3
	switch {
	case maxDecimalPlaces != nil:
		maximum = *maxDecimalPlaces
	case decimalPlaces != nil:
		minimum, maximum = *decimalPlaces, *decimalPlaces
	}

	if decimalSeparator == nil && thousandsSeparator == nil {
		locale, err := resolve(ctx, n.Locale)
		if err != nil {
			return nil, err
		}
		if code := valueOr(locale, ""); code != "" {
			return Localized{Digits: formatNumber(value, minimum, maximum, false), Locale: code}, nil
		}

		return formatNumber(value, minimum, maximum, true), nil
	}
	text := formatNumber(value, minimum, maximum, true)

	return strings.NewReplacer(",", valueOr(thousandsSeparator, ","), ".", valueOr(decimalSeparator, ".")).Replace(text), nil
}

// Format formats a number as an amount of the ISO 4217 currency, USD when
// empty, in English with the currency's decimal places, or as a [Localized]
// amount. Other values stay unchanged.
func (m Money[C]) Format(ctx C, state any) (any, error) {
	value, ok := Parse(state)
	if !ok {
		return state, nil
	}
	currency, err := resolve(ctx, m.Currency)
	if err != nil {
		return nil, err
	}
	divideBy, err := resolve(ctx, m.DivideBy)
	if err != nil {
		return nil, err
	}
	if divideBy != nil && *divideBy != 0 {
		value.Quo(value, big.NewRat(int64(*divideBy), 1))
	}
	decimalPlaces, err := resolve(ctx, m.DecimalPlaces)
	if err != nil {
		return nil, err
	}
	locale, err := resolve(ctx, m.Locale)
	if err != nil {
		return nil, err
	}

	return formatMoney(value, strings.ToUpper(cmp.Or(valueOr(currency, ""), "usd")), decimalPlaces, valueOr(locale, "")), nil
}

// Parse returns a number, a numeric.Decimal or numeric text as an exact
// decimal, using the shortest decimal form of floats.
func Parse(state any) (*big.Rat, bool) {
	if decimal, ok := state.(numeric.Decimal); ok {
		return new(big.Rat).SetString(decimal.String())
	}
	number := reflect.ValueOf(state)
	switch number.Kind() {
	case reflect.String:
		text := strings.TrimSpace(number.String())
		if !numericText.MatchString(text) {
			return nil, false
		}
		if _, err := strconv.ParseFloat(text, 64); err != nil {
			return nil, false
		}

		return new(big.Rat).SetString(text)
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return new(big.Rat).SetInt64(number.Int()), true
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Uintptr:
		return new(big.Rat).SetUint64(number.Uint()), true
	case reflect.Float32, reflect.Float64:
		return new(big.Rat).SetString(strconv.FormatFloat(number.Float(), 'f', -1, number.Type().Bits()))
	}

	return nil, false
}

// Text returns the text of a value, as PHP casts it to a string.
func Text(value any) (string, error) {
	switch value := value.(type) {
	case nil:
		return "", nil
	case string:
		return value, nil
	case bool:
		return strconv.FormatBool(value), nil
	case time.Time:
		return value.Format(time.DateTime), nil
	case json.Number:
		if !hasDecimalPart(value.String()) {
			return value.String(), nil
		}
		number, err := value.Float64()

		return FormatFloat(number), err
	case fmt.Stringer:
		return value.String(), nil
	}

	scalar := reflect.ValueOf(value)
	switch scalar.Kind() {
	case reflect.String:
		return scalar.String(), nil
	case reflect.Bool:
		return strconv.FormatBool(scalar.Bool()), nil
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return strconv.FormatInt(scalar.Int(), 10), nil
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Uintptr:
		return strconv.FormatUint(scalar.Uint(), 10), nil
	case reflect.Float32, reflect.Float64:
		return FormatFloat(scalar.Float()), nil
	}

	return "", fmt.Errorf("filament: a formatted value must be text, a number, a bool, a time or nil, got %T", value)
}

// resolve resolves a setting that may be unset, returning nil when it is.
func resolve[C, T any](ctx C, setting Setting[C, T]) (*T, error) {
	if setting == nil {
		return nil, nil
	}
	value, err := setting.Resolve(ctx)

	return &value, err
}

func valueOr[T any](value *T, fallback T) T {
	if value == nil {
		return fallback
	}

	return *value
}

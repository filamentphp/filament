// Package numbers formats numbers and money for text entries and stats.
package numbers

import (
	"fmt"
	"math"
	"math/big"
	"slices"
	"strconv"
	"strings"
	"unicode"
)

// Formatting that produces the same English text as Laravel's `Number` helper.

// currencySymbols are the English symbols that replace a currency's code, as ICU writes them.
var currencySymbols = map[string]string{
	"AUD": "A$", "BRL": "R$", "CAD": "CA$", "CNY": "CN¥", "EUR": "€", "GBP": "£", "HKD": "HK$",
	"ILS": "₪", "INR": "₹", "JPY": "¥", "KRW": "₩", "MXN": "MX$", "NZD": "NZ$", "PHP": "₱",
	"TWD": "NT$", "USD": "$", "VND": "₫", "XAF": "FCFA", "XCD": "EC$", "XOF": "F\u202fCFA", "XPF": "CFPF",
}

// currencyDecimalPlaces lists ICU's minor units for currencies that don't use two.
var currencyDecimalPlaces = map[string]int{
	"AFN": 0, "ALL": 0, "BIF": 0, "CLP": 0, "DJF": 0, "GNF": 0, "IQD": 0, "IRR": 0, "ISK": 0, "JPY": 0,
	"KMF": 0, "KPW": 0, "KRW": 0, "LAK": 0, "LBP": 0, "MGA": 0, "MMK": 0, "PYG": 0, "RSD": 0, "RWF": 0,
	"SLL": 0, "SOS": 0, "SYP": 0, "UGX": 0, "UYI": 0, "VND": 0, "VUV": 0, "XAF": 0, "XOF": 0, "XPF": 0,
	"BHD": 3, "JOD": 3, "KWD": 3, "LYD": 3, "OMR": 3, "TND": 3,
	"CLF": 4, "UYW": 4,
}

// Localized is rounded, ungrouped decimal text for the browser to localize.
type Localized struct {
	Digits, Locale, Currency string
}

// Round the decimal amount half to even before the browser localizes it.
// Dividing minor units as a float would lose cents on large integers.
func formatNumber(value *big.Rat, minimum, maximum int, grouped bool) string {
	maximum = max(maximum, 0)
	if places, exact := value.FloatPrec(); exact {
		maximum = min(maximum, places)
	}
	scale := new(big.Int).Exp(big.NewInt(10), big.NewInt(int64(maximum)), nil)
	scaled := new(big.Int).Mul(scale, value.Num())
	kept, remainder := new(big.Int).QuoRem(scaled.Abs(scaled), value.Denom(), new(big.Int))
	comparison := remainder.Lsh(remainder, 1).Cmp(value.Denom())
	if comparison > 0 || comparison == 0 && kept.Bit(0) == 1 {
		kept.Add(kept, big.NewInt(1))
	}

	digits := kept.String()
	if len(digits) <= maximum {
		digits = strings.Repeat("0", maximum+1-len(digits)) + digits
	}
	split := len(digits) - maximum
	integer, fraction := digits[:split], digits[split:]
	fraction = strings.TrimRight(fraction, "0")
	if len(fraction) < minimum {
		fraction += strings.Repeat("0", minimum-len(fraction))
	}

	var text strings.Builder
	if value.Sign() < 0 && kept.Sign() != 0 {
		text.WriteByte('-')
	}
	for index, digit := range integer {
		if grouped && index > 0 && (len(integer)-index)%3 == 0 {
			text.WriteByte(',')
		}
		text.WriteRune(digit)
	}
	if fraction != "" {
		text.WriteString("." + fraction)
	}

	return text.String()
}

// Grouped formats an exact decimal in English with commas between thousands
// and up to places decimal places, as Laravel's `Number::format()` does.
func Grouped(value *big.Rat, places int) string {
	return formatNumber(value, 0, places, true)
}

func formatMoney(amount *big.Rat, currency string, decimalPlaces *int, locale string) any {
	places, found := currencyDecimalPlaces[currency]
	if !found {
		places = 2
	}
	if decimalPlaces != nil {
		places = *decimalPlaces
	}
	text := formatNumber(amount, places, places, locale == "")
	if locale != "" {
		return Localized{Digits: text, Locale: locale, Currency: currency}
	}
	sign := ""
	if digits, negative := strings.CutPrefix(text, "-"); negative {
		sign, text = "-", digits
	}

	symbol, found := currencySymbols[currency]
	if !found {
		symbol = currency
	}
	if runes := []rune(symbol); unicode.IsLetter(runes[len(runes)-1]) {
		symbol += "\u00a0"
	}

	return sign + symbol + text
}

// FormatFloat writes a float as PHP casts it to a string, with 14
// significant digits and exponent form from 1.0E+14 or below 1.0E-4.
func FormatFloat(value float64) string {
	if value == 0 {
		if math.Signbit(value) {
			return "-0"
		}

		return "0"
	}

	scientific := strconv.FormatFloat(value, 'e', 13, 64)
	mantissa, exponentText, _ := strings.Cut(scientific, "e")
	exponent, _ := strconv.Atoi(exponentText)
	sign := ""
	if unsigned, negative := strings.CutPrefix(mantissa, "-"); negative {
		sign, mantissa = "-", unsigned
	}
	digits := strings.TrimRight(strings.Replace(mantissa, ".", "", 1), "0")

	if exponent < -4 || exponent >= 14 {
		fraction := "0"
		if len(digits) > 1 {
			fraction = digits[1:]
		}
		exponentSign := "+"
		if exponent < 0 {
			exponentSign = "-"
		}

		return fmt.Sprintf("%s%s.%sE%s%d", sign, digits[:1], fraction, exponentSign, max(exponent, -exponent))
	}

	point := exponent + 1
	switch {
	case exponent < 0:
		return sign + "0." + strings.Repeat("0", -exponent-1) + digits
	case len(digits) <= point:
		return sign + digits + strings.Repeat("0", point-len(digits))
	}

	return sign + digits[:point] + "." + digits[point:]
}

// hasDecimalPart reports whether numeric text is a float rather than an integer.
func hasDecimalPart(text string) bool {
	return slices.ContainsFunc([]byte(text), func(character byte) bool { return character == '.' || character == 'e' || character == 'E' })
}

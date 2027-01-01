package filament

import (
	"encoding/json"
	"maps"
)

// Mask is a dynamic mask for [TextInput.Mask], which the frontend registers by
// name with `registerMasks()` and which works out the pattern from what the
// user types. The server sends only its name and arguments, never code.
type Mask struct {
	name      string
	arguments map[string]any
}

// NewMask returns the dynamic mask the frontend registers as name, such as
// "cardNumber".
func NewMask(name string) *Mask {
	return &Mask{name: name}
}

// NewMoneyMask returns the built-in `money` mask, which groups whole digits
// and limits decimals, such as `1,234.56`. The frontend uses `.` as the
// decimal separator and 2 decimal places until MoneyDecimalSeparator and
// MoneyPrecision set others.
func NewMoneyMask() *Mask {
	return NewMask("money")
}

// Arguments sets the JSON values the frontend passes to the registered mask,
// replacing earlier ones.
func (m *Mask) Arguments(arguments map[string]any) *Mask {
	m.arguments = maps.Clone(arguments)

	return m
}

// MoneyDecimalSeparator sets the money mask's decimal separator. Until
// MoneyThousandsSeparator sets one, the frontend groups whole digits with
// `.` when the decimal separator is `,`, and `,` otherwise.
func (m *Mask) MoneyDecimalSeparator(separator string) *Mask {
	m.setArgument("decimalSeparator", separator)

	return m
}

// MoneyThousandsSeparator sets the money mask's thousands separator.
func (m *Mask) MoneyThousandsSeparator(separator string) *Mask {
	m.setArgument("thousandsSeparator", separator)

	return m
}

// MoneyPrecision sets how many decimal places the money mask allows.
func (m *Mask) MoneyPrecision(precision int) *Mask {
	m.setArgument("precision", precision)

	return m
}

func (m *Mask) setArgument(name string, value any) {
	if m.arguments == nil {
		m.arguments = map[string]any{}
	}
	m.arguments[name] = value
}

// MarshalJSON encodes the mask as the browser receives it, leaving out empty
// arguments, so a custom field's props can include it.
func (m *Mask) MarshalJSON() ([]byte, error) {
	mask := map[string]any{"name": m.name}
	if len(m.arguments) > 0 {
		mask["arguments"] = m.arguments
	}

	return json.Marshal(mask)
}

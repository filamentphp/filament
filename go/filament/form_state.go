package filament

import (
	"encoding/json"
)

// FormState holds the values of a form's fields, as the user last sent them.
// Callbacks read it from [Context].State, so a select's options can depend on
// another field. Each callback gets its own copy, so changing it doesn't
// change what other callbacks see.
type FormState map[string]any

// String returns the text value of the field name, or "" when it's empty or
// not text.
func (s FormState) String(name string) string {
	value, _ := s[name].(string)

	return value
}

// Set sets the value of the field name, such as nil to clear it. Later reads
// see it.
func (s FormState) Set(name string, value any) {
	s[name] = value
}

// Decode copies the values into dst, such as a pointer to a struct with a
// json-tagged field for each one.
func (s FormState) Decode(dst any) error {
	raw, err := json.Marshal(s)
	if err != nil {
		return err
	}

	return json.Unmarshal(raw, dst)
}

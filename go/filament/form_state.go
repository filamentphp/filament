package filament

import (
	"encoding/json"
	"strings"
)

// FormState holds the values of a form's fields, as the user last sent them.
// Callbacks read it from [Context].State, so a select's options can depend on
// another field. Each callback gets its own copy, so changing it doesn't
// change what other callbacks see.
//
// Values are nested by state path: a field's state path is its name, after
// the state paths of the components around it, such as `address.city` for a
// `city` field in a section with [Section.WithStatePath]("address"). Reads
// and writes take that path, and a `.` in it nests.
type FormState map[string]any

// Get returns the value at the state path path, such as "city" or
// "address.city", or nil when the form has no such value.
func (s FormState) Get(path string) any {
	value, _ := getPath(s, path)

	return value
}

// String returns the text value at the state path path, or "" when it's
// empty or not text.
func (s FormState) String(path string) string {
	value, _ := s.Get(path).(string)

	return value
}

// Set sets the value at the state path path, such as nil to clear it. Later
// reads see it.
func (s FormState) Set(path string, value any) {
	setPath(s, path, value)
}

// Decode copies the values into dst, such as a pointer to a struct with a
// json-tagged field for each one, and a nested struct for each state path
// that nests.
func (s FormState) Decode(dst any) error {
	raw, err := json.Marshal(s)
	if err != nil {
		return err
	}

	return json.Unmarshal(raw, dst)
}

// getPath returns the value at the state path path in values, following each
// `.` into an object.
func getPath(values map[string]any, path string) (any, bool) {
	segments := strings.Split(path, ".")

	for _, segment := range segments[:len(segments)-1] {
		inner, ok := values[segment].(map[string]any)
		if !ok {
			return nil, false
		}

		values = inner
	}

	value, ok := values[segments[len(segments)-1]]

	return value, ok
}

// setPath sets the value at the state path path in values, replacing anything
// on the way that isn't an object with one.
func setPath(values map[string]any, path string, value any) {
	segments := strings.Split(path, ".")

	for _, segment := range segments[:len(segments)-1] {
		inner, ok := values[segment].(map[string]any)
		if !ok {
			inner = map[string]any{}
			values[segment] = inner
		}

		values = inner
	}

	values[segments[len(segments)-1]] = value
}

// join returns parent and child joined with a `.`, or child alone without a
// parent.
func join(parent, child string) string {
	if parent == "" {
		return child
	}

	return parent + "." + child
}

package filament

import (
	"bytes"
	"crypto/rand"
	"encoding/json"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"
)

// FormState holds the values of a form's fields, as the user last sent them.
// Callbacks read it from [Context].State. Reads return detached values;
// use Set to publish changes within a callback.
//
// Values are nested by state path: a field's state path is its name, after
// the state paths of the components around it, such as `address.city` for a
// `city` field in a section with [ComponentBase.StatePath]("address"). Reads
// and writes take that path, and a `.` in it nests.
type FormState struct {
	// Every stored container is immutable. Forking a callback copies only
	// this handle; writes replace the containers along their path.
	root map[string]any
	// During hooks and writing methods, true marks explicit writes and
	// false marks containers created only to reach a descendant.
	written map[string]bool
	// Only on an initial fill, never copied to a callback or the browser.
	loaded              map[relatedKey]any
	dynamicInitialPaths map[string]bool
}

// NewFormState creates state detached from values, which may be nil.
func NewFormState(values map[string]any) *FormState {
	copied, _ := cloneStateValue(values).(map[string]any)
	if copied == nil {
		copied = map[string]any{}
	}

	return &FormState{root: copied}
}

// All returns a detached snapshot, preserving absent keys and nil values.
func (s *FormState) All() map[string]any {
	copied, _ := cloneValue(s.values()).(map[string]any)
	return copied
}

// MarshalJSON encodes the state as an object, or null for zero state or
// state decoded from null.
func (s *FormState) MarshalJSON() ([]byte, error) {
	return json.Marshal(s.values())
}

// UnmarshalJSON replaces the state from a JSON object, using the same
// native scalar conversions as decoding a map submission DTO.
func (s *FormState) UnmarshalJSON(data []byte) error {
	var values map[string]any
	if err := json.Unmarshal(data, &values); err != nil {
		return err
	}
	s.root = values

	return nil
}

func (s *FormState) values() map[string]any {
	if s == nil {
		return nil
	}

	return s.root
}

// Get returns the value at the state path path, such as "city" or
// "address.city", or nil when the form has no such value.
func (s *FormState) Get(path string) any {
	value, _ := getPath(s, path)

	return cloneValue(value)
}

// String returns the text value at the state path path, or "" when it's
// empty or not text.
func (s *FormState) String(path string) string {
	value, _ := s.Get(path).(string)

	return value
}

// A schema can reveal a child of a scalar default. An independently filled
// child takes precedence over the source of the rest of its row.
func (s *FormState) isDynamicInitialPath(path string) bool {
	for len(s.dynamicInitialPaths) > 0 {
		if dynamic, known := s.dynamicInitialPaths[path]; known {
			return dynamic
		}
		index := strings.LastIndexByte(path, '.')
		if index < 0 {
			break
		}
		path = path[:index]
	}

	return false
}

// Set sets the value at the state path path, such as nil to clear it. Later
// reads see it.
func (s *FormState) Set(path string, value any) {
	if s.written != nil {
		if previous, exists := getPath(s, path); exists {
			switch previous.(type) {
			case Items, map[string]any:
				maps.DeleteFunc(s.written, func(key string, _ bool) bool { return strings.HasPrefix(key, path+".") })
			}
		}
		for parent := path; strings.Contains(parent, "."); {
			parent = parent[:strings.LastIndex(parent, ".")]
			if _, exists := getPath(s, parent); exists {
				break
			}
			s.written[parent] = false
		}
		s.written[path] = true
	}
	s.set(path, value)
}

func (s *FormState) set(path string, value any) {
	s.root = setIn(s.root, strings.Split(path, "."), cloneStateValue(value)).(map[string]any)
}

func (s *FormState) sameValues(other *FormState) bool {
	return reflect.DeepEqual(s.values(), other.values())
}

// decode copies the values into dst, such as a pointer to a struct with a
// json-tagged field for each one, and a nested struct for each state path
// that nests, for [FormBase.SubmitUsing]. Like a method's arguments, the values must
// hold every field of dst that isn't optional, with a value that fits it, as
// serde requires a Laravel Rust submit handler's.
func (s *FormState) decode(dst any) error {
	raw, err := json.Marshal(s)
	if err != nil {
		return err
	}

	if err := json.Unmarshal(raw, dst); err != nil {
		return err
	}

	var values map[string]any
	if err := json.Unmarshal(raw, &values); err != nil {
		return err
	}

	if missing, invalid := missingArgument(values, reflect.TypeOf(dst).Elem()); invalid {
		return fmt.Errorf("the field %q is missing or doesn't fit", missing)
	}

	return nil
}

// Items is a collection field's value in a [FormState]: its items in the order the
// user arranged them, each with its key and its fields' values. State paths
// go through an item by its key, such as `members.k3f9.name`. It encodes to a
// JSON object keyed by item, in order.
type Items []Item

// Item is one item of a collection: its key, and its fields' values by name.
type Item struct {
	Key    string
	Values map[string]any
}

// Clone copies an item's values under a new key without sharing nested state.
func (i Item) Clone(key string) Item {
	values, _ := cloneValue(i.Values).(map[string]any)

	return Item{Key: key, Values: values}
}

// NewKey returns a random key not used by any existing item.
func (i Items) NewKey() string {
	return newItemKey(func(key string) bool {
		return slices.ContainsFunc(i, func(item Item) bool { return item.Key == key })
	})
}

func newItemKey(taken func(string) bool) string {
	const digits = "0123456789abcdefghijklmnopqrstuvwxyz"

	for {
		key := []byte(rand.Text()[:8])
		for index, character := range key {
			key[index] = digits[int(character)%len(digits)]
		}

		if !taken(string(key)) {
			return string(key)
		}
	}
}

// MarshalJSON encodes the items as an object keyed by item, in order.
func (i Items) MarshalJSON() ([]byte, error) {
	var buffer bytes.Buffer

	buffer.WriteByte('{')

	for index, item := range i {
		if index > 0 {
			buffer.WriteByte(',')
		}

		key, err := json.Marshal(item.Key)
		if err != nil {
			return nil, err
		}

		values := item.Values
		if values == nil {
			values = map[string]any{}
		}

		encoded, err := json.Marshal(values)
		if err != nil {
			return nil, err
		}

		buffer.Write(key)
		buffer.WriteByte(':')
		buffer.Write(encoded)
	}

	buffer.WriteByte('}')

	return buffer.Bytes(), nil
}

func (i Items) selectors(identity string) map[string]any {
	selectors := make(map[string]any, len(i))
	for _, item := range i {
		selectors[item.Key] = item.Values[identity]
	}

	return selectors
}

// itemKeys returns the item keys in value: a repeater's, or a list of them as
// the browser sends it. Anything else has none.
func itemKeys(value any) []string {
	var keys []string

	switch value := value.(type) {
	case Items:
		for _, item := range value {
			keys = append(keys, item.Key)
		}
	case []any:
		for _, key := range value {
			if text, ok := key.(string); ok {
				keys = append(keys, text)
			}
		}
	case []string:
		keys = slices.Clone(value)
	}

	return keys
}

// skeleton returns a repeater's value with an empty item at each of keys, in
// order, which the items' fields fill.
func skeleton(keys []string) Items {
	items := make(Items, 0, len(keys))
	for _, key := range keys {
		items = append(items, Item{Key: key, Values: map[string]any{}})
	}

	return items
}

// getPath returns the value at the state path path in values, following each
// `.` into an object or a repeater's item.
func getPath(values any, path string) (any, bool) {
	if state, ok := values.(*FormState); ok {
		values = state.values()
	}
	current := values

	for segment := range strings.SplitSeq(path, ".") {
		var ok bool

		switch inner := current.(type) {
		case map[string]any:
			current, ok = inner[segment]
		case Items:
			index := slices.IndexFunc(inner, func(item Item) bool { return item.Key == segment })
			if ok = index >= 0; ok {
				current = inner[index].Values
			}
		}

		if !ok {
			return nil, false
		}
	}

	return current, true
}

// setIn replaces only containers on the path. An item that isn't present
// yet is appended, preserving the order of existing items.
func setIn(container any, segments []string, value any) any {
	segment, rest := segments[0], segments[1:]

	at := func(previous any) any {
		if len(rest) == 0 {
			return value
		}

		return setIn(previous, rest, value)
	}

	switch inner := container.(type) {
	case map[string]any:
		inner = maps.Clone(inner)
		if inner == nil {
			inner = map[string]any{}
		}
		inner[segment] = at(inner[segment])

		return inner
	case Items:
		inner = slices.Clone(inner)
		index := slices.IndexFunc(inner, func(item Item) bool { return item.Key == segment })
		if index < 0 {
			inner = append(inner, Item{Key: segment, Values: map[string]any{}})
			index = len(inner) - 1
		}

		values, _ := at(inner[index].Values).(map[string]any)
		if values == nil {
			values = map[string]any{}
		}

		inner[index].Values = values

		return inner
	case []any, []string:
		// A repeater's item keys, as a hook may set them, become its items,
		// so setting a value in one keeps the others.
		return setIn(skeleton(itemKeys(inner)), segments, value)
	default:
		return setIn(map[string]any{}, segments, value)
	}
}

// relative returns the state path or key path as written relative to a
// container whose levels are levels, such as `["members", "k3f9"]` for a
// repeater item: a leading `/` starts from root instead, and each leading
// `../` leaves one level. A level is one name, state path, key or item key,
// even when it holds a `.`.
func relative(levels, root []string, path string) string {
	container, name := relativeScope(levels, root, path)

	return join(strings.Join(container, "."), name)
}

func relativeScope(levels, root []string, path string) ([]string, string) {
	if absolute, ok := strings.CutPrefix(path, "/"); ok {
		return root, absolute
	}

	depth := len(levels)

	for {
		rest, ok := strings.CutPrefix(path, "../")
		if !ok {
			break
		}

		path = rest
		depth = max(depth-1, 0)
	}

	return levels[:depth], path
}

// join returns parent and child joined with a `.`, or child alone without a
// parent.
func join(parent, child string) string {
	if parent == "" {
		return child
	}

	return parent + "." + child
}

// validItemKey reports whether key can key a repeater's item: it can't hold
// a `.`, which would nest the item's state path.
func validItemKey(key string) bool {
	if key == "" || len(key) > 64 {
		return false
	}

	return !strings.ContainsFunc(key, func(character rune) bool {
		return (character < 'a' || character > 'z') && (character < 'A' || character > 'Z') &&
			(character < '0' || character > '9') && character != '-' && character != '_'
	})
}

// browserItems returns the skeleton of the items whose keys are in value,
// which their fields fill.
func browserItems(value any) any {
	seen := map[string]bool{}
	keys := slices.DeleteFunc(itemKeys(value), func(key string) bool {
		repeated := seen[key]
		seen[key] = true

		return repeated || !validItemKey(key)
	})

	return skeleton(keys)
}

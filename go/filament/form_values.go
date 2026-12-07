package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strconv"
	"strings"
)

// resolveLimit is how many times a form's components may be resolved again
// as their values fill in.
const resolveLimit = 32

func (f *Form) unstable(key string) error {
	return fmt.Errorf("filament: the components of the form %q kept changing as their values filled in", key)
}

// fillMissing gives each field of the form that has no value in values the
// one source returns for it, or its default, until the fields that appear
// for the new values have one too. A repeater's value becomes the skeleton of
// its items, and with convert, every other field's becomes the type its React
// component sends. Fields with items hold at most their MaxItems, and
// together the form's: more from the browser, which sends their item keys
// as lists, fail with a 422, and more from the server, such as a fill or a
// hook, fail with an error naming the field. A non-nil browser means the
// source is the browser's input, and the items it places add to that running
// total across calls, so a request's passes share the form's limit. It
// returns the form's components for the final values.
func (f *Form) fillMissing(ctx context.Context, key string, values FormState, convert bool, browser *int, source func(field *formField, path string) (any, bool)) (*tree, error) {
	formMax, err := f.maxItems.resolve(ctx, nil)
	if err != nil {
		return nil, err
	}

	total := cmp.Or(browser, new(int))

	for range resolveLimit {
		resolved, err := f.tree(ctx, key, values)
		if err != nil {
			return nil, err
		}

		// Each field's value is placed first, so that converting one, or
		// working out a default, reads the earlier ones as converted or
		// defaulted, and the later ones as the source has them.
		type missing struct {
			index int
			value any
			ok    bool
		}

		var placed []missing

		seen := map[string]bool{}

		for _, index := range resolved.fields() {
			entry := &resolved.entries[index]
			if _, ok := getPath(values, entry.path); ok || seen[entry.path] {
				continue
			}

			seen[entry.path] = true

			value, ok := source(entry.field, entry.path)
			if ok {
				values.Set(entry.path, value)
			}

			placed = append(placed, missing{index: index, value: value, ok: ok})
		}

		state := copyState(values)

		for _, item := range placed {
			entry := &resolved.entries[item.index]
			field := entry.field
			here := resolved.contextFor(ctx, item.index, state)
			value := item.value

			switch {
			case !item.ok:
				value, err = field.defaultValue(here, state)
			case browser != nil && field.ItemSchema() != nil:
				// The browser sends a field's items as their keys in order.
				keys, _ := value.([]any)
				value, err = field.toBrowser(here, state, keys)
			case convert || field.ItemSchema() != nil:
				value, err = field.toBrowser(here, state, value)
			}

			if err != nil {
				return nil, err
			}

			if items, isItems := value.(Items); isItems && item.ok {
				*total += len(items)

				if err := f.checkItems(here, field, entry.path, key, len(items), *total, formMax, browser != nil); err != nil {
					return nil, err
				}
			}

			values.Set(entry.path, value)
			state.Set(entry.path, cloneValue(value))
		}

		changed := len(placed) > 0

		if !changed {
			return resolved, nil
		}
	}

	return nil, f.unstable(key)
}

// checkItems checks that the field with items at path, which holds count
// items, holds at most its MaxItems, and that the form's fields hold at most
// formMax items in total. Like the form's, the field's limit resolves
// without the form's state, which the browser sent.
func (f *Form) checkItems(here *Context, field *formField, path, key string, count, total, formMax int, browser bool) error {
	maxItems, err := field.maxItems.resolve(here, nil)
	if err != nil {
		return err
	}

	switch {
	case count > maxItems && browser:
		return invalidArguments(path, fmt.Sprintf("The %s field may not have more than %d items.", path, maxItems))
	case total > formMax && browser:
		return invalidArguments("state", fmt.Sprintf("The form may not have more than %d items.", formMax))
	case count > maxItems:
		return fmt.Errorf("filament: the field %q of the form %q holds %d items, more than its MaxItems of %d", path, key, count, maxItems)
	case total > formMax:
		return fmt.Errorf("filament: the fields of the form %q hold %d items, more than its MaxItems of %d", key, total, formMax)
	}

	return nil
}

// collect returns the values in from of the fields of resolved, without
// those of fields no longer there.
func collect(resolved *tree, from FormState) FormState {
	values := FormState{}

	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		value, _ := getPath(from, entry.path)

		if entry.itemSchema() != nil {
			value = skeleton(itemKeys(value))
		}

		values.Set(entry.path, value)
	}

	return values
}

// initialState returns each field's default, replaced by any filled value. A
// repeater filled with a list gets the keys `0`, `1` and so on, so its items
// have the same keys each time the form fills.
func (f *Form) initialState(ctx context.Context, key string) (FormState, error) {
	filled, err := f.filledValues(ctx, key)
	if err != nil {
		return nil, err
	}

	values := FormState{}

	resolved, err := f.fillMissing(ctx, key, values, true, nil, func(field *formField, path string) (any, bool) {
		value, ok := getPath(filled, path)
		if !ok {
			return nil, false
		}

		if field.ItemSchema() == nil {
			return value, true
		}

		// The items' fields find their values under the keys given here.
		items := keyedItems(value)
		setPath(filled, path, items)

		return items, true
	})
	if err != nil {
		return nil, err
	}

	return collect(resolved, values), nil
}

// keyedItems returns a repeater's filled value, or one a callback set, as
// items: a list gets the keys `0`, `1` and so on, and an object keeps its
// keys, in sorted order, as a map has none. A key that can't key an item,
// such as one with a `.`, gets the first unused number instead, so the same
// value gets the same keys each time. An item that isn't an object is empty.
func keyedItems(value any) Items {
	item := func(value any) map[string]any {
		values, _ := value.(map[string]any)
		if values == nil {
			values = map[string]any{}
		}

		return values
	}

	switch value := value.(type) {
	case []any:
		items := make(Items, 0, len(value))
		for index, values := range value {
			items = append(items, Item{Key: strconv.Itoa(index), Values: item(values)})
		}

		return items
	case map[string]any:
		keys := slices.Sorted(maps.Keys(value))
		taken := map[string]bool{}

		for _, key := range keys {
			taken[key] = validItemKey(key)
		}

		items := make(Items, 0, len(value))
		next := 0

		for _, key := range keys {
			itemKey := key
			for !validItemKey(itemKey) || (itemKey != key && taken[itemKey]) {
				itemKey = strconv.Itoa(next)
				next++
			}

			taken[itemKey] = true
			items = append(items, Item{Key: itemKey, Values: item(value[key])})
		}

		return items
	}

	return Items{}
}

// setItems reports whether value is a repeater's items as a callback set
// them, a list or an object of their values, rather than its items or their
// keys, and returns them as items.
func setItems(value any) (Items, bool) {
	switch value := value.(type) {
	case []any:
		if slices.ContainsFunc(value, func(item any) bool { _, isKey := item.(string); return !isKey }) {
			return keyedItems(value), true
		}
	case map[string]any:
		return keyedItems(value), true
	}

	return nil, false
}

// submittedState returns the values that validation and callbacks see for a
// request: each field's value in input, which is keyed by state path as the
// browser holds it, or its default, and the initial value of each field
// that's disabled, or hidden by a fixed value or a callback, since the user
// can't change it. A field hidden by an Expr keeps the browser's value, as
// the browser may show it. Keys that aren't the fields' are dropped. Which
// fields there are, and which are locked, is worked out from these values,
// so each pass works them out again from input, with the initial values of
// the fields the last pass found locked, until the locked fields settle. A
// field that a value from the browser locked is unlocked again once that
// value resets.
func (f *Form) submittedState(ctx context.Context, key string, input map[string]any, browser bool) (FormState, error) {
	var (
		initial FormState
		// locked are the locked fields' state paths, in the order the form
		// holds them, so a repeater's come before its items' fields', and
		// their values.
		locked []lockedValue
	)

	for range resolveLimit {
		values := FormState{}

		for _, at := range locked {
			// A field inside a locked repeater only takes its initial value
			// in an item the repeater still has.
			if outer := innermost(locked, at.path); outer != "" && !itemExists(values, outer, at.path) {
				continue
			}

			values.Set(at.path, cloneValue(at.value))
		}

		var total *int
		if browser {
			total = new(int)
		}

		// A repeater's item keys become the items its fields' values nest
		// under.
		resolved, err := f.fillMissing(ctx, key, values, false, total, func(_ *formField, path string) (any, bool) {
			value, ok := input[path]

			return value, ok
		})
		if err != nil {
			return nil, err
		}

		var now []string

		seen := map[string]bool{}

		for _, index := range resolved.fields() {
			path := resolved.entries[index].path
			if seen[path] {
				continue
			}

			seen[path] = true

			isLocked, err := resolved.pathLocked(ctx, path, values)
			if err != nil {
				return nil, err
			}

			if isLocked {
				now = append(now, path)
			}
		}

		if slices.EqualFunc(now, locked, func(path string, at lockedValue) bool { return path == at.path }) {
			return collect(resolved, values), nil
		}

		if initial == nil && len(now) > 0 {
			if initial, err = f.filled(ctx, key); err != nil {
				return nil, err
			}
		}

		locked = locked[:0:0]

		for _, path := range now {
			// A field that wasn't there when the form filled, such as one in
			// an item the user added, starts with its default.
			value, ok := getPath(initial, path)
			if !ok {
				if fields := resolved.fieldsAt(path); len(fields) > 0 {
					if value, err = resolved.entries[fields[0]].field.defaultValue(resolved.contextFor(ctx, fields[0], values), values); err != nil {
						return nil, err
					}
				}
			}

			locked = append(locked, lockedValue{path: path, value: value})
		}
	}

	return nil, f.unstable(key)
}

// lockedValue is the state path of a field the user can't change, and the
// value it holds instead of the browser's.
type lockedValue struct {
	path  string
	value any
}

// innermost returns the longest of the locked paths that path is inside, or
// "" when it's inside none.
func innermost(locked []lockedValue, path string) string {
	outer := ""

	for _, at := range locked {
		if strings.HasPrefix(path, at.path+".") && len(at.path) > len(outer) {
			outer = at.path
		}
	}

	return outer
}

// itemExists reports whether values hold the item of the repeater at outer
// that path, inside it, goes through.
func itemExists(values FormState, outer, path string) bool {
	item, _, _ := strings.Cut(strings.TrimPrefix(path, outer+"."), ".")
	_, ok := getPath(values, outer+"."+item)

	return ok
}

// filled returns the form's initial values, as [Form.initialState] returns
// them, which a request loads once, however many times it needs them, as
// filling them may query the database.
func (f *Form) filled(ctx context.Context, key string) (FormState, error) {
	if values, ok := memoOf(ctx).fill(key); ok {
		return values, nil
	}

	values, err := f.initialState(ctx, key)
	if err != nil {
		return nil, err
	}

	memoOf(ctx).keepFill(key, values)

	return values, nil
}

// complete gives each field without a value in state its default, such as
// those of a repeater's new item, or of fields that a
// [ComponentBase.SchemaUsing] callback returns for the new values.
func (f *Form) complete(ctx context.Context, key string, state FormState) error {
	_, err := f.fillMissing(ctx, key, state, false, nil, func(*formField, string) (any, bool) { return nil, false })

	return err
}

// changedState returns the values in after that the browser should set, by
// state path: those of the form's fields that differ from what it sent in
// input and aren't locked for after, and those it has none for, a locked
// one's as before holds it, in the type the frontend sends, as filled values
// are, and a repeater's as its item keys. The user can't change a field
// that's disabled, or hidden by a fixed value or a callback, so neither can
// a hook, and the browser gets no value for the hidden one.
func (f *Form) changedState(ctx context.Context, key string, input map[string]any, before, after FormState) (FormState, error) {
	resolved, err := f.tree(ctx, key, after)
	if err != nil {
		return nil, err
	}

	// Through JSON, so each value the browser sent compares as it holds it.
	input, err = jsonValues(input)
	if err != nil {
		return nil, fmt.Errorf("filament: the values sent to a method of the form %q: %w", key, err)
	}

	changes := FormState{}

	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		field := entry.field

		isLocked, err := resolved.pathLocked(ctx, entry.path, after)
		if err != nil {
			return nil, err
		}

		// The browser holds no value for a field hidden by a fixed value or
		// a callback, and gets none.
		hides, err := resolved.withholds(ctx, entry.path, after)
		if err != nil {
			return nil, err
		}

		if hides {
			continue
		}

		// The user can't change a locked field, so neither can a hook: its
		// value only reaches the browser when it doesn't have one, as the
		// request left it.
		value := after.Get(entry.path)
		if previous, ok := getPath(before, entry.path); ok && isLocked {
			value = previous
		}

		if value, err = normalize(value); err != nil {
			return nil, fmt.Errorf("filament: the values a method of the form %q changed: %w", key, err)
		}

		here := resolved.contextFor(ctx, index, after)

		if value, err = field.toBrowser(here, after, value); err != nil {
			return nil, err
		}

		// Through JSON again, so the browser's value compares as it holds it.
		if value, err = normalize(field.flat(value)); err != nil {
			return nil, err
		}

		sent, wasSent := input[entry.path]
		if wasSent {
			// What the browser holds: a field with items holds a list of
			// their keys, which converting keeps only if they can key an
			// item. Anything else holds no items, which the browser gets.
			if _, isList := sent.([]any); isList && field.ItemSchema() != nil {
				if sent, err = field.toBrowser(here, after, sent); err != nil {
					return nil, err
				}

				sent = field.flat(sent)
			}

			if reflect.DeepEqual(sent, value) || isLocked {
				continue
			}
		}

		changes[entry.path] = value
	}

	return changes, nil
}

// flat returns the form's state as the browser holds it: each field's, by
// state path, and a repeater's as its item keys in order, without the values
// of fields hidden by a fixed value or a callback, which the browser never
// shows, and which the server resets to their initial values anyway.
func flat(ctx context.Context, resolved *tree, state FormState) (map[string]any, error) {
	values := map[string]any{}

	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]

		hides, err := resolved.withholds(ctx, entry.path, state)
		if err != nil {
			return nil, err
		}

		if !hides {
			values[entry.path] = entry.field.flat(state.Get(entry.path))
		}
	}

	return values, nil
}

// filledValues returns the values that [Form.FillUsing] loads for the
// form whose absolute key is key, with
// numbers as `json.Number`, so large IDs keep their digits.
func (f *Form) filledValues(ctx context.Context, key string) (map[string]any, error) {
	if f.fill == nil {
		return nil, nil
	}

	value, err := f.fill(newContext(ctx, nil))
	if err != nil {
		return nil, err
	}

	values, err := jsonValues(value)
	if errors.Is(err, errNotAnObject) {
		return nil, fmt.Errorf("filament: the values of the form %q aren't a JSON object", key)
	}

	if err != nil {
		return nil, fmt.Errorf("filament: encoding the values of the form %q: %w", key, err)
	}

	return values, nil
}

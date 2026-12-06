package filament

import (
	"encoding/json"
	"slices"
	"strings"
)

// runHooks runs the after-state-updated hooks of the fields at the state
// paths in updated, in the order of their last change, each with ctx and so
// with the values the ones before it set, and with its field's value in old
// as ctx.Old. Hooks of fields that are disabled or hidden for the current
// values, or that aren't in the form, are skipped. It returns the components
// around those fields that have hooks, which run once these did, with
// [Form.runBubbled].
func (f *Form) runHooks(ctx *Context, key string, updated []string, old map[string]any) ([]bubbledHook, error) {
	var bubbled []bubbledHook

	for position, path := range updated {
		// A field changed more than once runs once, in the place of its last
		// change.
		if slices.Contains(updated[position+1:], path) {
			continue
		}

		// The hooks before may have changed which fields there are.
		resolved, err := f.tree(ctx, key, ctx.State)
		if err != nil {
			return nil, err
		}

		// Fields that share the state path each run their own hook.
		for _, index := range resolved.fieldsAt(path) {
			hidden, disabled, err := resolved.hiddenDisabled(index, ctx, ctx.State)
			if err != nil {
				return nil, err
			}

			if hidden || disabled {
				continue
			}

			field := resolved.entries[index].field()

			if hook := field.afterStateUpdatedHook(); hook != nil {
				here, err := resolved.contextFor(index, ctx, ctx.State)
				if err != nil {
					return nil, err
				}

				// Without an old value, a hook gets nil, even for a multiple
				// select.
				if value := old[path]; value != nil {
					here.Old = field.hydrate(value)
				}

				if err := hook(here); err != nil {
					return nil, err
				}
			}

			bubbled = bubble(resolved, resolved.ancestors(index), bubbled)
		}
	}

	return bubbled, nil
}

// bubbledHook is a component whose hook runs once the hooks of the fields
// inside it did: where it was, and its key and type, which tell whether the
// component there is still the same one.
type bubbledHook struct {
	location string
	key      string
	kind     string
	// props are a layout component's props, such as a section's heading, as
	// JSON.
	props string
}

// bubbledOf returns the identity of the entry's component.
func bubbledOf(entry *entry) bubbledHook {
	found := bubbledHook{location: entry.location, key: entry.key, kind: entry.kind()}

	switch entry.component.(type) {
	case nil, field, *Form, Renderer:
	default:
		if props, err := json.Marshal(entry.component.Node().Props); err == nil {
			found.props = string(props)
		}
	}

	return found
}

// bubble adds the components among indexes that have hooks to bubbled, once
// each, and returns it.
func bubble(resolved *tree, indexes []int, bubbled []bubbledHook) []bubbledHook {
	for _, index := range indexes {
		entry := &resolved.entries[index]
		if found := bubbledOf(entry); entry.hook() != nil && !slices.Contains(bubbled, found) {
			bubbled = append(bubbled, found)
		}
	}

	return bubbled
}

// runBubbled runs the hooks of the bubbled components once each, those
// deepest inside the form first, skipping those no longer in the form,
// hidden or disabled. A component that an earlier hook replaced, such as by
// changing what a [DynamicContainer] returns, is no longer there, even in the
// same place.
func (f *Form) runBubbled(ctx *Context, key string, bubbled []bubbledHook) error {
	slices.SortStableFunc(bubbled, func(left, right bubbledHook) int {
		return strings.Count(right.location, "/") - strings.Count(left.location, "/")
	})

	for _, found := range bubbled {
		resolved, err := f.tree(ctx, key, ctx.State)
		if err != nil {
			return err
		}

		index := slices.IndexFunc(resolved.entries, func(entry entry) bool { return bubbledOf(&entry) == found })
		if index < 0 {
			continue
		}

		hook := resolved.entries[index].hook()
		if hook == nil {
			continue
		}

		hidden, disabled, err := resolved.hiddenDisabled(index, ctx, ctx.State)
		if err != nil {
			return err
		}

		if hidden || disabled {
			continue
		}

		here, err := resolved.contextFor(index, ctx, ctx.State)
		if err != nil {
			return err
		}

		if err := hook(here); err != nil {
			return err
		}
	}

	return nil
}

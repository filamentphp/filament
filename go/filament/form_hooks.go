package filament

import (
	"fmt"
	"slices"
	"strings"
)

// runHooks runs the after-state-updated hooks of the fields at the state
// paths in updated, in the order of their last change, each with ctx and so
// with the values the ones before it set, and with its field's value in old
// as ctx.Old. Hooks of fields that are disabled or hidden for the current
// values, or that aren't in the form, are skipped. The hooks of the
// components around them run once these did, with [Form.runBubbled].
func (f *Form) runHooks(ctx *Context, key string, updated []string, old map[string]any) error {
	for position, path := range updated {
		// A field changed more than once runs once, in the place of its last
		// change.
		if slices.Contains(updated[position+1:], path) {
			continue
		}

		// The hooks before may have changed which fields there are.
		resolved, err := f.tree(ctx, key, ctx.State)
		if err != nil {
			return err
		}

		// Fields that share the state path each run their own hook.
		for _, index := range resolved.fieldsAt(path) {
			hidden, disabled, err := resolved.hiddenDisabled(index, ctx, ctx.State)
			if err != nil {
				return err
			}

			if hidden || disabled {
				continue
			}

			field := resolved.entries[index].field()

			if hook := field.afterStateUpdatedHook(); hook != nil {
				here, err := resolved.contextFor(index, ctx, ctx.State)
				if err != nil {
					return err
				}

				// Without an old value, a hook gets nil, even for a multiple
				// select.
				if value := old[path]; value != nil {
					here.Old = field.toBrowser(value)
				}

				if err := hook(here); err != nil {
					return err
				}
			}
		}
	}

	return nil
}

// change is what changed in a request, whose surrounding components' hooks
// run once the fields' own did: the value at a state path, which the user
// changed, or the component at an absolute key, whose writing method ran,
// such as a repeater's add.
type change struct {
	path      string
	component string
}

// starts returns, for each component that holds the change now, it and the
// components around it, innermost first: those around each shown, enabled
// field at the path, or the component at the key and those around it.
func (c change) starts(resolved *tree, ctx *Context) ([][]int, error) {
	if c.component != "" {
		index := resolved.indexOf(c.component)
		if index < 0 {
			return nil, nil
		}

		return [][]int{append([]int{index}, resolved.ancestors(index)...)}, nil
	}

	var starts [][]int

	for _, index := range resolved.fieldsAt(c.path) {
		hidden, disabled, err := resolved.hiddenDisabled(index, ctx, ctx.State)
		if err != nil {
			return nil, err
		}

		if !hidden && !disabled {
			starts = append(starts, resolved.ancestors(index))
		}
	}

	return starts, nil
}

// runBubbled runs the hooks of the components around what changed, once
// each, those deepest inside the form first, skipping hidden and disabled
// ones. Which components are around a change is worked out from the form as
// it is before each hook runs, as a field's own hook is: a hook belongs to
// whatever holds the changed value now, so a component that an earlier hook
// replaced, such as by changing what a [DynamicContainer] returns, doesn't
// run, and the one that now holds the value does. A component is known by the
// change it's around and how many hooked components around it are outside it, so one that ran
// stays run when a hook moves it, such as by adding a component before it,
// or replaces it with another at that level. Hooks that keep adding
// components with hooks around a change fail the request.
func (f *Form) runBubbled(ctx *Context, key string, changed []change) error {
	// ran holds each run component, as the change, which component holding
	// it, and how many hooked components outside it.
	var ran [][3]int

	runs, limit := 0, -1

	for {
		resolved, err := f.tree(ctx, key, ctx.State)
		if err != nil {
			return err
		}

		type around struct {
			change, start int
			chain         []int
		}

		var chains []around

		for changeIndex, change := range changed {
			starts, err := change.starts(resolved, ctx)
			if err != nil {
				return err
			}

			for start, chain := range starts {
				// Only hooked components count as levels, from the outside
				// in, so a hook that adds, removes or replaces components
				// inside itself doesn't shift the levels of the hooks around
				// it, which run after it.
				chain = slices.DeleteFunc(chain, func(index int) bool { return resolved.entries[index].hook() == nil })
				slices.Reverse(chain)
				chains = append(chains, around{change: changeIndex, start: start, chain: chain})
			}
		}

		next := -1

		var pending []int

		for _, held := range chains {
			for level, index := range held.chain {
				entry := &resolved.entries[index]
				if entry.hook() == nil || slices.Contains(ran, [3]int{held.change, held.start, level}) {
					continue
				}

				if !slices.Contains(pending, index) {
					pending = append(pending, index)
				}

				if next < 0 || depth(&resolved.entries[next]) < depth(entry) {
					next = index
				}
			}
		}

		if next < 0 {
			return nil
		}

		// Every hook due at first runs, and a few more that the hooks'
		// changes add.
		if limit < 0 {
			limit = len(pending) + resolveLimit
		}

		if runs >= limit {
			return fmt.Errorf("filament: the components of the form %q kept changing as their hooks ran", key)
		}

		runs++

		for _, held := range chains {
			for level, index := range held.chain {
				if index == next {
					ran = append(ran, [3]int{held.change, held.start, level})
				}
			}
		}

		hidden, disabled, err := resolved.hiddenDisabled(next, ctx, ctx.State)
		if err != nil {
			return err
		}

		if hidden || disabled {
			continue
		}

		here, err := resolved.contextFor(next, ctx, ctx.State)
		if err != nil {
			return err
		}

		if err := resolved.entries[next].hook()(here); err != nil {
			return err
		}
	}
}

// depth returns how deep inside the form the entry is.
func depth(entry *entry) int {
	return strings.Count(entry.location, "/")
}

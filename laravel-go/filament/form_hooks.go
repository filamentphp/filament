package filament

import (
	"fmt"
	"slices"
	"strings"
)

// Hooks can reorder a dynamic schema, and fields with different keys can share a path.
type hookIdentity struct {
	key, path string
}

// runHooks runs the after-state-updated hooks of the fields at the state
// paths in updated, in the order of their last change, each with ctx and so
// with the values the ones before it set, and with its field's value in request.Old
// as ctx.Old. Hooks of fields that are disabled or hidden for the current
// values, or that aren't in the form, are skipped. The hooks of the
// components around them run once these did, with [formSettings.runBubbled].
func (f *formSettings) runHooks(ctx *Context, key string, updated []string, request *methodRequest, direct map[hookIdentity]bool) error {
	var resolved *tree

	for position, path := range updated {
		// Only a hook can change the schema while these paths are processed.
		if resolved == nil {
			var err error
			if resolved, err = f.browserTree(ctx, key, ctx.State, request.State); err != nil {
				return err
			}
		}
		ran := false

		// Fields that share the state path each run their own hook.
		for _, index := range resolved.fieldsAt(path) {
			hidden, disabled, _, err := resolved.hiddenDisabled(ctx, index, ctx.State)
			if err != nil {
				return err
			}

			if hidden || disabled {
				continue
			}

			field := resolved.entries[index].field

			// A collection and its children can change together. Run its hook once during bubbling.
			if field.ItemSchema() != nil {
				continue
			}

			if hook := field.afterUpdated; hook != nil {
				here := resolved.contextFor(ctx, index, ctx.State)
				here.laterUpdates = updated[position+1:]

				// Without an old value, a hook gets nil, even for a multiple
				// select.
				// The old value's numbers convert as a filled value's do.
				if value := request.Old[path]; value != nil {
					if err := field.ValidateBrowserState(ctx, path, value); err != nil {
						return err
					}
					if value, err = normalize(value); err != nil {
						return err
					}

					if here.Old, err = field.toBrowser(here, ctx.State, value); err != nil {
						return err
					}
				}

				if err := hook(here); err != nil {
					return err
				}
				direct[hookIdentity{resolved.entries[index].key, path}] = true

				// The hook changed the state in place, so the next field's
				// hidden and disabled are worked out again.
				resolved.forget()
				ran = true
			}
		}
		if ran {
			resolved = nil
		}
	}

	return nil
}

// change is what changed in a request, whose surrounding components' hooks
// run once the fields' own did: the value at a state path, which the user
// changed, or the component at an absolute key, whose writing method ran,
// such as a repeater's add.
type change struct {
	path       string
	components []*entry
	// Track the hooked levels around each start even when a validating
	// action must wait for field changes to bubble before it can write.
	pendingMethod bool
	ran           [][2]int
}

// starts returns, for each component that holds the change now, it and the
// components around it, innermost first: those around each shown, enabled
// field at the path, or the component at the key and those around it.
func (c change) starts(ctx *Context, resolved *tree) ([][]int, error) {
	if len(c.components) > 0 {
		for _, previous := range c.components {
			index := resolved.indexOf(previous.key)
			// A fixed layout can be reused across items. Match the same
			// instance in the same keyed scope, not a replacement at its position.
			if settings := settingsOf(previous.component); previous.key == "" && settings != nil {
				index = slices.IndexFunc(resolved.entries, func(current entry) bool {
					return settingsOf(current.component) == settings && slices.Equal(current.keys, previous.keys) && slices.Equal(current.container, previous.container)
				})
			}
			if index >= 0 {
				return [][]int{append([]int{index}, resolved.ancestors(index)...)}, nil
			}
		}

		return nil, nil
	}

	var starts [][]int

	for _, index := range resolved.fieldsAt(c.path) {
		hidden, disabled, _, err := resolved.hiddenDisabled(ctx, index, ctx.State)
		if err != nil {
			return nil, err
		}

		if !hidden && !disabled {
			chain := resolved.ancestors(index)
			if resolved.entries[index].itemSchema() != nil {
				chain = append([]int{index}, chain...)
			}
			starts = append(starts, chain)
		}
	}

	return starts, nil
}

// runBubbled runs the hooks of the components around what changed, once
// each, those deepest inside the form first, skipping hidden and disabled
// ones. Which components are around a change is worked out from the form as
// it is before each hook runs, as a field's own hook is: a hook belongs to
// whatever holds the changed value now, so a component that an earlier hook
// replaced, such as by changing what a [ComponentBase.Schema] callback
// returns, doesn't run, and the one that now holds the value does. A
// component is known by the change it's around and how many hooked
// components around it are outside it, so one that ran stays run when a hook
// moves it, such as by adding a component before it, or replaces it with
// another at that level. Hooks that keep adding
// components with hooks around a change fail the request. The form's own
// hooks run last, once a request, after a change inside it: formHookRan
// remembers that they did.
func (f *formSettings) runBubbled(ctx *Context, key string, input map[string]any, changed []change, direct map[hookIdentity]bool, formHookRan *bool) error {
	runs, limit := 0, -1
	anyChange := false

	for {
		resolved, err := f.browserTree(ctx, key, ctx.State, input)
		if err != nil {
			return err
		}

		type around struct {
			change, start int
			chain         []int
		}

		var chains []around

		for changeIndex, change := range changed {
			starts, err := change.starts(ctx, resolved)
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
				anyChange = anyChange || !change.pendingMethod
			}
		}

		next := -1

		var pending []int

		for _, held := range chains {
			if changed[held.change].pendingMethod {
				continue
			}
			for level, index := range held.chain {
				entry := &resolved.entries[index]
				// A slot edit must not repeat its owner's direct hook. A write is a separate change.
				if len(changed[held.change].components) == 0 && direct[hookIdentity{entry.key, entry.path}] {
					continue
				}
				if slices.Contains(changed[held.change].ran, [2]int{held.start, level}) {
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
			if anyChange && !*formHookRan && f.afterUpdated != nil {
				*formHookRan = true
				around := whereOf(ctx)
				around.tree = resolved

				return f.afterUpdated(at(ctx, around, ctx.State))
			}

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
					changed[held.change].ran = append(changed[held.change].ran, [2]int{held.start, level})
				}
			}
		}

		hidden, disabled, _, err := resolved.hiddenDisabled(ctx, next, ctx.State)
		if err != nil {
			return err
		}

		if hidden || disabled {
			continue
		}

		if err := resolved.entries[next].hook()(resolved.contextFor(ctx, next, ctx.State)); err != nil {
			return err
		}
	}
}

func depth(entry *entry) int {
	return strings.Count(entry.location, "/")
}

// lastChanges returns the state paths in updated that are the form's fields
// in resolved, each once, in the place of its last change. The browser
// decides how long updated is, so this takes one pass.
func lastChanges(resolved *tree, updated []string) []string {
	last := map[string]int{}

	for position, path := range updated {
		if len(resolved.fieldsAt(path)) > 0 {
			last[path] = position
		}
	}

	changes := make([]string, 0, len(last))

	for position, path := range updated {
		if at, ok := last[path]; ok && at == position {
			changes = append(changes, path)
		}
	}

	return changes
}

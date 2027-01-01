package filament

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"math"
	"reflect"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// resolveLimit is how many times a form's components may be resolved again
// as their values fill in.
const resolveLimit = 32

type fieldSource func(*formField, string) (any, bool, error)

// A scalar opening argument needs representation conversion, not FillUsing.
// Invalid rows stay empty until the draft determines the field at this path.
type argumentValue struct {
	value any
	items func() (Items, error)
	err   error
}

// A list may represent either values or item keys as the schema settles.
// Keep its original declaration until we know which shape to submit.
type draftEdit struct {
	field        *formField
	argument     *argumentValue
	deferredRows int
}

func (d draftEdit) sameRows(field *formField) bool {
	if d.field.ItemSchema() == nil || field.ItemSchema() == nil {
		return d.field.ItemSchema() == nil && field.ItemSchema() == nil
	}
	key, value := d.field.MapItem()
	nextKey, nextValue := field.MapItem()

	return d.field.SimpleItem() == field.SimpleItem() && d.field.ItemIdentity() == field.ItemIdentity() && key == nextKey && value == nextValue
}

// Derived values are already in browser representation. Other locked fields
// keep their original sources as their conversion settings settle.
type protectedValues struct {
	locked    map[string]lockedValue
	derived   map[string]any
	projected *FormState
	converted bool
}

func (p *protectedValues) derivedValue(entry *entry) (any, bool) {
	if p == nil || entry.field.deriveUsing == nil {
		return nil, false
	}
	_, locked := p.locked[entry.path]
	value, derived := p.derived[entry.path]

	return value, locked && derived
}

// A partial write leaves the list itself absent. Its fields still come
// from the hook, even when the surrounding items come from a record.
type partialItems Items

func (f *formSettings) unstable(key string) error {
	return fmt.Errorf("filament: the components of the form %q kept changing as their values filled in", key)
}

// fillMissing gives each field of the form that has no value in values the
// one source returns for it, or its default, until the fields that appear
// for the new values have one too. A repeater's value becomes the skeleton of
// its items, and with convert, every other field's becomes the type its React
// component sends. Fields with items hold at most their MaxItemsForProcessing, and
// together the form's: more from the browser, which sends their item keys
// as lists, fail with a 422, and more from the server, such as a fill or a
// hook, fail with an error naming the field. A non-nil browser means the
// source is the browser's input, and the items it places add to that running
// total across calls, so a request's passes share the form's limit. It
// returns the form's components for the final values.
func (f *formSettings) fillMissing(ctx context.Context, key string, values *FormState, convert bool, browser *int, source fieldSource, protected *protectedValues) (*tree, error) {
	formMax, err := f.maxItemsForProcessing.resolve(ctx, nil)
	if err != nil {
		return nil, err
	}

	total := cmp.Or(browser, new(int))
	filledItems := NewFormState(nil)
	var edited *FormState
	plainLists := map[string]int{}
	var filledItemPaths []string
	// withheld holds the paths filled while their field couldn't list its
	// options for the values filled so far, as before a sibling it filters by.
	withheld := map[string]bool{}
	var draftEdits map[string]draftEdit
	if f.openingArgument != "" && !convert {
		draftEdits = map[string]draftEdit{}
	}

	for pass := range resolveLimit {
		resolved, err := f.treeForEdits(ctx, key, values, draftEdits)
		if err != nil {
			return nil, err
		}

		// A fixed list may contain the field that replaces a provisional
		// repeater with a select. Give its rows the shared budget first,
		// including when replaying the draft for a post-hook render.
		fixedRowsPending := false
		if !convert {
			for _, index := range resolved.fields() {
				entry := &resolved.entries[index]
				// A provisional select can become a repeater as well as the reverse.
				if draftEdits == nil && entry.fromDynamicSchema && entry.field.relationship == nil {
					draftEdits = map[string]draftEdit{}
				}
				if !entry.fromDynamicSchema && entry.itemSchema() != nil {
					if _, present := getPath(values, entry.path); !present {
						fixedRowsPending = true
					}
				}
			}
		}

		if pass == 0 && browser == nil {
			// Defaults can add items to a form that already holds some.
			for _, count := range resolved.itemCounts {
				*total += count
			}
		}

		// A linked policy with a fill hook needs the whole layout before the
		// individual fields convert their values. An action override fills it itself.
		if convert && source == nil {
			for _, fill := range resolved.linkedFills {
				entry := &resolved.entries[fill.index]
				if _, exists := getPath(filledItems, entry.path); exists {
					continue
				}
				here := resolved.contextFor(ctx, fill.index, values)
				here.subject = entry.owner
				var schema []Component
				for _, index := range entry.children {
					schema = append(schema, resolved.entries[index].component)
				}
				data, err := fill.model.load(here, here, schema, fill.record)
				if err != nil {
					return nil, err
				}
				filledItems.Set(entry.path, data)
			}
		}

		// Each field's value is placed first, so that converting one, or
		// working out a default, reads the earlier ones as converted or
		// defaulted, and the later ones as the source has them.
		type missing struct {
			index    int
			value    any
			ok       bool
			fill     bool
			edits    partialItems
			supplied int
		}

		var placed []missing
		stateChanged := false
		var invalidRows error
		reserved := 0
		replaced := map[string]bool{}
		seen := map[string]bool{}

		for _, index := range resolved.fields() {
			index = resolved.collectionSource(index)
			entry := &resolved.entries[index]
			// Only a collection can fill the children of browser keys shared with a helper.
			if !convert && entry.itemSchema() == nil && len(resolved.fieldsAt(entry.path)) > 1 {
				for _, other := range resolved.fieldsAt(entry.path) {
					if resolved.entries[other].itemSchema() != nil {
						index = resolved.collectionSource(other)
						entry = &resolved.entries[index]

						break
					}
				}
			}
			if fixedRowsPending && entry.fromDynamicSchema && entry.itemSchema() != nil && entry.field.relationship == nil {
				if _, present := getPath(values, entry.path); !present {
					continue
				}
			}
			if seen[entry.path] || insidePaths(entry.path, replaced) {
				continue
			}
			seen[entry.path] = true

			var value any
			var fromItems bool
			current, present := getPath(values, entry.path)
			if present && withheld[entry.path] && !entry.field.linksUnavailable {
				// Fill it again now that it lists every option.
				present = false
				delete(withheld, entry.path)
			}
			if present {
				_, plain := plainLists[entry.path]
				edit, supplied := draftEdits[entry.path]
				sameRows := !supplied || edit.sameRows(entry.field)
				if sameRows && edit.deferredRows > 0 {
					// A later declaration may allow more rows at the same path.
					check := resolved.itemCheck(ctx, entry.path, key, formMax, browser != nil)
					if err := check(edit.deferredRows, *total); err != nil {
						invalidRows = err
						continue
					}
					sameRows = false
				}
				if sameRows && (!plain || entry.field.relationship == nil) {
					// A sibling can change conversion settings. Reproject the
					// original scalar, not a previous (possibly lossy) conversion.
					if edit.argument != nil {
						if edit.argument.err != nil {
							invalidRows = edit.argument.err
							continue
						}
						placed = append(placed, missing{index: index, value: edit.argument.value, ok: true})
					}
					// A schema callback can reveal a stricter field after this
					// list was counted. Check it without adding the items again.
					if items, ok := current.(Items); ok && (supplied || len(resolved.fieldsAt(entry.path)) > 1) {
						check := resolved.itemCheck(ctx, entry.path, key, formMax, browser != nil)
						if err := check(len(items), *total-len(items)); err != nil {
							if !supplied {
								return nil, err
							}
							// Re-read under the tighter budget before visiting children.
							sameRows = false
						}
					}

					if sameRows {
						continue
					}
				}

				// Re-read a replaced field or a helper that filled this path before
				// the relationship appeared, before resolving any children.
				branch := func(path string) bool {
					return path == entry.path || strings.HasPrefix(path, entry.path+".")
				}
				maps.DeleteFunc(draftEdits, func(path string, _ draftEdit) bool { return branch(path) })
				for path, count := range plainLists {
					if branch(path) {
						*total -= count
						delete(plainLists, path)
					}
				}
				replaced[entry.path] = true
				filledItemPaths = slices.DeleteFunc(filledItemPaths, branch)
			} else {
				value, fromItems = getPath(filledItems, entry.path)
			}
			stateChanged = true
			// A default or newly loaded collection can supply the item without
			// consulting source. Its derived children still take precedence.
			if derived, ok := protected.derivedValue(entry); ok {
				values.Set(entry.path, derived)

				continue
			}
			inherited := fromItems
			if convert && f.saveAction != nil && f.saveAction.create != nil {
				if fixed, exists := f.saveAction.fill[entry.path]; exists {
					value, fromItems = fixed, true
					inherited = false
				}
			}

			var edits partialItems
			var changed bool
			if edited != nil {
				_, changed = getPath(edited, entry.path)
			}
			ok := fromItems
			if changed || !ok && !slices.ContainsFunc(filledItemPaths, func(path string) bool {
				return strings.HasPrefix(entry.path, path+".")
			}) {
				if convert && entry.subject != nil && entry.subject.view != nil {
					value, ok, err = resolved.viewFieldValue(ctx, index, values)
					if err != nil {
						return nil, err
					}
				} else if source != nil {
					value, ok, err = source(entry.field, entry.path)
					if err != nil {
						return nil, err
					}
					fromItems = false
					edits, _ = value.(partialItems)
				}
				// A dynamic schema can reveal a field after the initial fill.
				// An existing owner's attribute, even null, precedes the default.
				if !ok && entry.owner != nil && (convert || entry.itemSchema() == nil || entry.field.relationship != nil) {
					value, ok, err = resolved.persistenceFieldValue(ctx, index, values, f.persistence)
					if err != nil {
						return nil, err
					}
					fromItems = ok
				}
			}
			// A row inherits its source until a field supplies its own value. Even
			// a server fill can be replaced by a transform reading mount arguments.
			if values.dynamicInitialPaths != nil {
				field := entry.field
				switch {
				case field.fillUsing != nil:
					values.dynamicInitialPaths[entry.path] = true
				case !ok:
					values.dynamicInitialPaths[entry.path] = !entry.hasFixedDefault(ctx)
				case !inherited:
					values.dynamicInitialPaths[entry.path] = false
				}
			}
			item := missing{index: index, value: value, ok: ok, fill: convert || fromItems, edits: edits}
			// An omitted scalar's default can look like row keys. A repeater
			// replacing it must start from its own default instead.
			dynamicScalar := entry.fromDynamicSchema && entry.itemSchema() == nil
			// Mapped collections must keep their authorized records and selectors.
			if draftEdits != nil && (ok || dynamicScalar) && !item.fill && entry.field.relationship == nil {
				argument, _ := value.(*argumentValue)
				draftEdits[entry.path] = draftEdit{field: entry.field, argument: argument}
				if argument != nil {
					value, item.value = argument.value, argument.value
				}
			}
			if ok {
				// Defaults must leave room for supplied siblings even when they come later.
				if entry.itemSchema() != nil {
					if items, ok := value.(Items); ok {
						item.supplied = len(items)
					} else {
						item.supplied, err = wire.ItemCount(value)
						if err != nil {
							return nil, err
						}
					}
					if edit, supplied := draftEdits[entry.path]; supplied {
						// Check nested edits and flat browser keys before expanding any
						// rows. Never expose a provisional over-budget list to siblings.
						check := resolved.itemCheck(ctx, entry.path, key, formMax, browser != nil)
						if item.supplied > 0 && check(item.supplied, *total+reserved) != nil {
							edit.deferredRows = item.supplied
							value, item.supplied = Items{}, 0
						} else if edit.argument != nil && edit.argument.items != nil {
							items, err := edit.argument.items()
							if _, invalid := errors.AsType[*wire.RequestError](err); invalid {
								edit.argument = &argumentValue{err: err}
							} else if err != nil {
								return nil, err
							} else {
								edit.argument = nil
							}
							value, item.supplied = items, len(items)
						}
						draftEdits[entry.path] = edit
						item.value = value
					}
					reserved += item.supplied
				}
				values.Set(entry.path, value)
			}

			placed = append(placed, item)
		}

		state := copyState(values)

		for _, item := range placed {
			reserved -= item.supplied
			entry := &resolved.entries[item.index]
			field := entry.field
			here := resolved.contextFor(ctx, item.index, state)
			value := item.value
			var check func(count, otherItems int) error

			if !item.ok {
				if field.ItemSchema() != nil {
					check = resolved.itemCheck(ctx, entry.path, key, formMax, browser != nil)
					otherItems := *total + reserved
					here.where.checkDefaultItems = func(count int) error { return check(count, otherItems) }
				}
				value, err = field.defaultValue(here, state)
			} else if item.fill {
				value, err = field.fillValue(here, state, value)
			} else if field.ItemSchema() == nil && draftEdits[entry.path].argument != nil {
				value, err = field.toBrowser(here, state, value)
				if err == nil {
					err = field.ValidateBrowserState(ctx, entry.path, value)
				}
				stateChanged = stateChanged || !reflect.DeepEqual(value, values.Get(entry.path))
			} else if field.ItemSchema() == nil && protected != nil {
				if at, locked := protected.locked[entry.path]; locked && !at.defaulted {
					value, err = field.toBrowser(here, state, at.value)
					protected.converted = protected.converted || !reflect.DeepEqual(value, item.value)
					protected.projected.Set(entry.path, value)
				}
			}
			if err != nil {
				return nil, err
			}
			if field.linksUnavailable && (!item.ok || item.fill) {
				withheld[entry.path] = true
			}

			if field.ItemSchema() != nil && (!item.ok || item.fill) {
				if item.edits != nil {
					if edited == nil {
						edited = NewFormState(nil)
					}
					edited.Set(entry.path, Items(item.edits))
					value = value.(Items).withEdits(Items(item.edits), field.ItemIdentity())
				}
				// Keep transformed child sources before reducing the parent to
				// its keys, including defaults introduced after initial filling.
				filledItems.Set(entry.path, cloneValue(value))
				if (f.persistence == nil || field.fillUsing != nil) && (field.relationship == nil || entry.subject == nil || entry.subject.view == nil) {
					filledItemPaths = append(filledItemPaths, entry.path)
				}
			}

			switch {
			case browser != nil && item.ok && !item.fill && field.ItemSchema() != nil:
				// The browser sends a field's items as their keys in order,
				// and a locked field holds the server's items.
				if _, isItems := value.(Items); !isItems {
					keys, _ := value.([]any)
					value = keys
				}

				value, err = field.toBrowser(here, state, value)
			case field.ItemSchema() != nil:
				value, err = field.toBrowser(here, state, value)
			}

			if err != nil {
				return nil, err
			}

			if items, isItems := value.(Items); isItems {
				if check == nil {
					check = resolved.itemCheck(ctx, entry.path, key, formMax, browser != nil)
				}
				// Only count realized rows here: a later fill can shrink its reservation.
				if err := check(len(items), *total); err != nil {
					return nil, err
				}
				*total += len(items)
				if (f.persistence != nil || draftEdits != nil) && field.relationship == nil {
					plainLists[entry.path] = len(items)
				}
			}

			values.Set(entry.path, value)
			state.Set(entry.path, cloneValue(value))
		}

		if stateChanged {
			continue
		}
		if invalidRows != nil {
			return nil, invalidRows
		}
		if convert {
			derived, err := resolved.derivedValues(ctx, values)
			if err != nil {
				return nil, err
			}
			for path, value := range derived {
				if !reflect.DeepEqual(values.Get(path), value) {
					if values.dynamicInitialPaths != nil {
						values.dynamicInitialPaths[path] = true
					}
					values.Set(path, value)
					stateChanged = true
				}
			}
		}
		if !stateChanged {
			return resolved, nil
		}
	}

	return nil, f.unstable(key)
}

func (t *tree) derivedValues(ctx context.Context, state *FormState) (map[string]any, error) {
	if len(t.derivedIndexes) == 0 {
		return nil, nil
	}
	values := make(map[string]any, len(t.derivedIndexes))
	for _, index := range t.derivedIndexes {
		entry := &t.entries[index]
		field := entry.field
		_, disabled, _, err := t.hiddenDisabled(ctx, index, state)
		if err != nil {
			return nil, err
		}
		if !disabled {
			continue
		}
		here := t.contextFor(ctx, index, state)
		denial, err := componentAttributeDenial(here, field.attributeCase, true)
		if err != nil {
			return nil, err
		}
		if denial != nil {
			continue
		}
		submitted, err := field.submittedDisabled.resolve(here, state)
		if err != nil {
			return nil, err
		}
		if !submitted {
			continue
		}

		value, err := field.deriveUsing(newContext(here, state))
		if err != nil {
			return nil, err
		}
		value, err = normalize(value)
		if err != nil {
			return nil, err
		}
		values[entry.path], err = field.toBrowser(here, state, value)
		if err != nil {
			return nil, err
		}
	}

	return values, nil
}

// Fields sharing a list each constrain it. Resolve each limit with its own
// subject but without the form state the browser sent.
func (t *tree) maxItemsForProcessingAt(ctx context.Context, path string) (int, error) {
	limit := math.MaxInt
	for _, index := range t.fieldsAt(path) {
		entry := &t.entries[index]
		if entry.itemSchema() == nil {
			continue
		}

		maximum, err := entry.field.maxItemsForProcessing.resolve(t.contextFor(ctx, index, nil), nil)
		if err != nil {
			return 0, err
		}
		limit = min(limit, maximum)
	}

	return limit, nil
}

// Resolve the field limit once for both the default and its transformed items.
func (t *tree) itemCheck(ctx context.Context, path, key string, formMax int, browser bool) func(count, otherItems int) error {
	maxItemsForProcessing, err := t.maxItemsForProcessingAt(ctx, path)

	return func(count, otherItems int) error {
		if err != nil {
			return err
		}
		if count > maxItemsForProcessing {
			if browser {
				return wire.InvalidArguments(path, localization.Get(ctx, "filament-forms::validation.items.max", "attribute", path, "max", maxItemsForProcessing))
			}

			return fmt.Errorf("filament: the field %q of the form %q holds %d items, more than its MaxItemsForProcessing of %d", path, key, count, maxItemsForProcessing)
		}
		if count > formMax-otherItems {
			if browser {
				return wire.InvalidArguments("state", localization.Get(ctx, "filament-forms::validation.form.max_items", "max", formMax))
			}

			return fmt.Errorf("filament: the fields of the form %q exceed its MaxItemsForProcessing of %d", key, formMax)
		}

		return nil
	}
}

// Repeaters sharing a state path hold one list towards the form limit.
func (t *tree) itemCounts(yield func(string, int) bool) {
	for path, indexes := range t.byPath {
		if slices.ContainsFunc(indexes, func(index int) bool { return t.entries[index].itemSchema() != nil }) {
			value, _ := getPath(t.values, path)
			if !yield(path, len(itemKeys(value))) {
				return
			}
		}
	}
}

// A plain helper sharing a collection's path cannot supply its records,
// their attributes or the identity metadata kept on keyed items.
func (t *tree) collectionSource(index int) int {
	entry := &t.entries[index]
	if entry.owner == nil && len(t.fieldsAt(entry.path)) > 1 {
		for _, other := range t.fieldsAt(entry.path) {
			if t.entries[other].owner != nil {
				return other
			}
		}
	}
	if entry.owner != nil && entry.itemSchema() != nil && entry.field.relationship == nil {
		for _, other := range t.fieldsAt(entry.path) {
			if t.entries[other].field.relationship != nil {
				return other
			}
		}
	}

	return index
}

// A later schema can replace a plain list with a relationship at the same path.
func (t *tree) plainLists() map[string]bool {
	paths := map[string]bool{}
	for _, index := range t.fields() {
		entry := &t.entries[t.collectionSource(index)]
		if entry.itemSchema() != nil && entry.field.relationship == nil {
			paths[entry.path] = true
		}
	}

	return paths
}

// collect keeps the current fields, optionally leaving one branch out to refill.
func collect(resolved *tree, from *FormState, except string) *FormState {
	values := NewFormState(nil)

	for _, index := range resolved.fields() {
		entry := &resolved.entries[resolved.collectionSource(index)]
		if except != "" && (entry.path == except || strings.HasPrefix(entry.path, except+".")) {
			continue
		}
		if entry.itemSchema() != nil {
			if _, exists := getPath(values, entry.path); exists {
				continue
			}
		}
		value, _ := getPath(from, entry.path)

		if entry.itemSchema() != nil {
			value = entry.field.itemSkeleton(value)
		}

		values.Set(entry.path, value)
	}

	return values
}

// initialState returns each field's default, replaced by any filled value. A
// repeater filled with a list gets the keys `0`, `1` and so on, so its items
// have the same keys each time the form fills.
func (f *formSettings) initialState(ctx context.Context, key string) (*FormState, error) {
	var source fieldSource
	var loaded map[relatedKey]any
	if f.persistence != nil && (f.saveAction == nil || f.saveAction.create == nil) {
		if err := f.persistence.read(newContext(ctx, nil)); err != nil {
			return nil, err
		}
		bound := newContext(ctx, nil)
		loaded, _ = ctx.Value(editFillKey{}).(map[relatedKey]any)
		if loaded == nil {
			loaded = map[relatedKey]any{}
			bound.Context = context.WithValue(bound.Context, editFillKey{}, loaded)
		}
		ctx = bound
	}
	if f.persistence == nil || f.saveAction != nil {
		filled, err := f.filledValues(ctx, key)
		if err != nil {
			return nil, err
		}
		if filled == nil && f.saveAction != nil && f.saveAction.create == nil && f.saveAction.resourceAction.source != nil {
			owner := f.saveAction.resourceAction.source
			here := newContext(ctx, nil)
			record, err := here.Subject[Record]()
			if err != nil || record == nil {
				return nil, err
			}
			values := maps.Clone(record.Attributes)
			if owner.attributes != nil {
				row, err := owner.projectSourceRecord(ctx, record, nil)
				if err != nil {
					return nil, err
				}
				values = row.Attributes
			} else if only := intersectAllowed(owner.source.only, owner.source.recordOnly); only != nil {
				maps.DeleteFunc(values, func(name string, _ any) bool { return !slices.Contains(only, name) })
			}
			if mutate := f.saveAction.mutateRecordDataUsing; mutate != nil {
				values, err = mutate(here, values)
				if err != nil {
					return nil, err
				}
			}
			source = func(field *formField, _ string) (any, bool, error) {
				value, ok := values[field.persistenceColumn(nil)]

				return value, ok, nil
			}
		} else if filled != nil {
			source = func(_ *formField, path string) (any, bool, error) {
				value, ok := getPath(filled, path)

				return value, ok, nil
			}
		}
	}

	values := NewFormState(nil)
	// An editor starts with browser values, but still fills missing defaults.
	convert := f.schema == nil || !f.schema.editsDraft
	if memo := memoOf(ctx); convert && memo != nil && len(memo.surfacePath) > 0 {
		values.dynamicInitialPaths = map[string]bool{}
	}
	resolved, err := f.fillMissing(ctx, key, values, convert, nil, source, nil)
	if err != nil {
		return nil, err
	}

	filled := collect(resolved, values, "")
	if f.saveAction != nil && f.saveAction.replicate != nil {
		copyOwnedRecords(resolved, filled)
	}
	filled.loaded = loaded
	filled.dynamicInitialPaths = values.dynamicInitialPaths

	return filled, nil
}

// initialStateFrom fills the form from stored values instead of its FillUsing callback.
func (f *formSettings) initialStateFrom(ctx context.Context, key string, values map[string]any) (*FormState, error) {
	stored := *f
	stored.fillUsing = func(*Context) (any, error) { return values, nil }

	return stored.initialState(ctx, key)
}

// keyedItems returns a repeater's filled value, or one a callback set, as
// items: a list gets the keys `0`, `1` and so on, and an object keeps its
// keys, in sorted order, as a map has none. A key that can't key an item,
// such as one with a `.`, gets the first unused number instead, so the same
// value gets the same keys each time. With simple, the name of the one field
// each item holds, each value becomes an item holding it under that name.
// Otherwise an item that isn't an object is empty.
func keyedItems(value any, simple string) Items {
	item := func(value any) map[string]any {
		if simple != "" {
			return setIn(map[string]any{}, strings.Split(simple, "."), value).(map[string]any)
		}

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

func (s *FormState) itemEdits(path, identity string, written map[string]bool) Items {
	edits, _ := s.Get(path).(Items)
	for _, edit := range edits {
		// Replacing a whole item without a selector creates a new record.
		// Only a field edit inherits the old selector.
		if _, supplied := edit.Values[identity]; !supplied && written[path+"."+edit.Key] {
			edit.Values[identity] = nil
		}
	}

	return edits
}

// A write below a collection keeps its order and selectors. New keys append,
// and an explicit change of record leaves the old record's fields behind.
func (i Items) withEdits(edits Items, identity string) Items {
	positions := make(map[string]int, len(i))
	for index, item := range i {
		positions[item.Key] = index
	}
	for _, edit := range edits {
		index, retained := positions[edit.Key]
		selector, supplied := edit.Values[identity]
		if !retained {
			i = append(i, Item{Key: edit.Key, Values: map[string]any{identity: selector}})
		} else if supplied && !sameSelector(selector, i[index].Values[identity]) {
			i[index].Values = map[string]any{identity: selector}
		}
	}

	return i
}

// setItems reports whether value is a collection's items as a callback set
// them, a list or an object of their values, rather than its items or their
// keys, and returns them as items. A value that isn't made of items has the
// shape field fills from.
func setItems(field Field, value any) (Items, bool, error) {
	switch value.(type) {
	case nil, Items, []string:
		return nil, false, nil
	}

	value, err := writtenCollection(value)
	if err != nil {
		return nil, false, err
	}

	isObject := func(item any) bool { _, ok := item.(map[string]any); return ok }
	isKey := func(item any) bool { _, ok := item.(string); return ok }
	var values []any

	switch value := value.(type) {
	case []any:
		if !slices.ContainsFunc(value, func(item any) bool { return !isKey(item) }) {
			return nil, false, nil
		}
		values = value
	case map[string]any:
		values = slices.Collect(maps.Values(value))
	default:
		return nil, false, nil
	}

	if slices.ContainsFunc(values, func(item any) bool { return !isObject(item) }) {
		value, err = field.FilledItems(value)
		if err != nil {
			return nil, false, err
		}
	}

	return keyedItems(value, ""), true, nil
}

// writtenTexts returns the items field fills from a list of text that a
// callback sets, which would otherwise be read as item keys, or value.
func writtenTexts(field Field, value any) any {
	collection, err := writtenCollection(value)
	list, isList := collection.([]any)
	if err != nil || !isList || len(list) == 0 || slices.ContainsFunc(list, func(item any) bool { _, ok := item.(string); return !ok }) {
		return value
	}
	filled, err := field.FilledItems(list)
	if err != nil {
		return value
	}

	return filled
}

// writtenCollection returns a map or slice of any type, such as
// map[string]string, as map[string]any or []any, with its entries as JSON
// decodes them. An entry that's already a map stays as it is, so [Items]
// inside it keep their order.
func writtenCollection(value any) (any, error) {
	entry := func(value reflect.Value) (any, error) {
		if values, ok := value.Interface().(map[string]any); ok {
			return values, nil
		}

		return normalize(value.Interface())
	}
	collection := reflect.ValueOf(value)
	_, encodes := value.(json.Marshaler)

	switch {
	case !encodes && collection.Kind() == reflect.Slice && collection.Type().Elem().Kind() != reflect.Uint8:
		entries := make([]any, collection.Len())
		for index := range entries {
			var err error
			if entries[index], err = entry(collection.Index(index)); err != nil {
				return nil, err
			}
		}

		return entries, nil
	case !encodes && collection.Kind() == reflect.Map && collection.Type().Key().Kind() == reflect.String:
		entries := make(map[string]any, collection.Len())
		for key, item := range collection.Seq2() {
			decoded, err := entry(item)
			if err != nil {
				return nil, err
			}
			entries[key.String()] = decoded
		}

		return entries, nil
	}

	return normalize(value)
}

// Submitted arguments nest rows, unlike the browser's flat state. Keep the
// rows here so each descendant is read only once the schema declares it.
func argumentSource(ctx context.Context, input map[string]any) fieldSource {
	argument := NewFormState(input)
	original := map[string]any{}

	return func(field *formField, path string) (any, bool, error) {
		value, exists := getPath(argument, path)
		if !exists {
			return nil, false, nil
		}
		// A sibling can replace a collection with a different row shape or
		// a scalar. Only the nested lookup uses the prepared rows.
		if _, prepared := value.(Items); prepared {
			value = original[path]
		}
		if field.ItemSchema() == nil {
			return &argumentValue{value: value}, true, nil
		}
		_, list := value.([]any)
		_, object := value.(map[string]any)
		if key, _ := field.MapItem(); value != nil && !list && (key == "" || !object) {
			return &argumentValue{value: Items{}, err: badSurfaceArguments(ctx)}, true, nil
		}

		return &argumentValue{value: value, items: func() (Items, error) {
			rows, err := field.FilledItems(value)
			if err != nil {
				return nil, err
			}
			if field.SimpleItem() == "" {
				values, _ := rows.([]any)
				for _, row := range values {
					if _, ok := row.(map[string]any); !ok {
						return Items{}, badSurfaceArguments(ctx)
					}
				}
			}
			items := keyedItems(rows, field.SimpleItem())
			original[path] = value
			argument.Set(path, items)

			return field.itemSkeleton(items), nil
		}}, true, nil
	}
}

func (f *formSettings) submittedSource(ctx context.Context, input map[string]any, browser bool) fieldSource {
	return func(field *formField, path string) (any, bool, error) {
		value, ok := input[path]
		// A hook may reveal a field whose browser edit is read only on a later pass.
		if browser && ok {
			if err := field.ValidateBrowserState(ctx, path, value); err != nil {
				return nil, false, err
			}
		}
		identity := field.ItemIdentity()
		if !ok || identity == "" {
			return value, ok, nil
		}
		keys, isList := value.([]any)
		rows := func() (Items, error) {
			items, _ := browserItems(keys).(Items)
			// Dropping invalid or repeated keys from an owned list could turn
			// malformed input into a request to delete the omitted records.
			if browser && (identity == "type" || f.persistence != nil && field.relationship != nil) && (!isList || len(items) != len(keys)) {
				return nil, wire.InvalidArguments(path, localization.Get(ctx, "filament-forms::validation.collection_keys"))
			}
			for index := range items {
				item := join(path, items[index].Key)
				selector := input[join(item, identity)]
				if browser && identity == "type" {
					name, _ := selector.(string)
					_, wholeItem := input[item]
					_, wholeData := input[join(item, field.ItemDataPath())]
					if strings.TrimSpace(name) == "" || wholeItem || wholeData {
						return nil, wire.InvalidArguments(item, localization.Get(ctx, "filament-forms::validation.builder.invalid_block"))
					}
				}
				items[index].Values[identity] = cloneValue(selector)
			}

			return items, nil
		}
		if f.openingArgument != "" && isList {
			return &argumentValue{value: keys, items: rows}, true, nil
		}
		items, err := rows()
		if !isList || err != nil {
			return value, true, err
		}

		return items, true, nil
	}
}

// A field that a browser value locked can become editable again once that
// value resets. Resolve the schema from the source and each pass's protected
// values until the locked paths and their conversions settle.
func (f *formSettings) restoreState(ctx context.Context, key string, browser bool, source fieldSource) (*FormState, error) {
	initial := initialValues{restoreMissing: true}
	var (
		// locked are the locked fields' state paths, in the order the form
		// holds them, and their values.
		locked  []lockedValue
		derived map[string]any
	)
	projected := NewFormState(nil)

	for range resolveLimit {
		values := NewFormState(nil)

		lockedAt := make(map[string]lockedValue, len(locked))
		for _, at := range locked {
			lockedAt[at.path] = at
		}

		var total *int
		if browser {
			total = new(int)
		}

		// A repeater's item keys become the items its fields' values nest
		// under, in the order the browser sent them. A locked field's value
		// is placed as its turn comes, as the browser's are, so one inside
		// an item only takes it in an item the repeater still has, and a
		// repeater's items are placed before their fields'.
		protected := &protectedValues{locked: lockedAt, derived: derived, projected: NewFormState(nil)}
		var filledHelpers map[string]bool
		if browser && f.persistence != nil && initial.state == nil {
			filledHelpers = map[string]bool{}
		}
		resolved, err := f.fillMissing(ctx, key, values, false, total, func(field *formField, path string) (any, bool, error) {
			if at, isLocked := lockedAt[path]; isLocked {
				// Defaults must read this pass's earlier fields, including
				// omitted editable defaults that depend on restored values.
				if at.defaulted {
					return nil, false, nil
				}

				if field.ItemSchema() == nil {
					if value, ok := getPath(projected, path); ok {
						return cloneValue(value), true, nil
					}
				}

				return cloneValue(at.value), true, nil
			}

			value, supplied, err := source(field, path)
			if filledHelpers != nil && !supplied && field.ItemSchema() == nil {
				submitted, fixed := field.submitted.Value()
				filledHelpers[path] = fixed && !submitted
			}

			return value, supplied, err
		}, protected)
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

		if !protected.converted && slices.EqualFunc(now, locked, func(path string, at lockedValue) bool { return path == at.path }) {
			// Derive only after protection settles. Replay the sources so defaults
			// and locks that depend on a derived value see the new result.
			next, err := resolved.derivedValues(ctx, values)
			if err != nil {
				return nil, err
			}
			if !maps.EqualFunc(derived, next, reflect.DeepEqual) {
				derived = next

				continue
			}

			return collect(resolved, values, ""), nil
		}

		projected = protected.projected
		locked = locked[:0:0]
		restored := copyState(values)
		restoredItems := map[string]bool{}
		missingItems := map[string]bool{}
		missing := map[string]bool{}

		for _, path := range now {
			// Restored parents already contain their descendants. Restoring
			// obsolete browser paths separately would recreate removed items.
			if insidePaths(path, restoredItems) {
				continue
			}
			if insidePaths(path, missingItems) {
				missing[path] = true
				continue
			}
			value, ok, err := f.initialValue(ctx, key, resolved, &initial, restored, path)
			if err != nil {
				return nil, err
			}
			field := resolved.entries[resolved.fieldsAt(path)[0]].field
			if ok {
				restored.Set(path, cloneValue(value))
				if field.ItemSchema() != nil {
					restoredItems[path] = true
				}
			} else {
				missing[path] = true
				if field.ItemSchema() != nil {
					missingItems[path] = true
				}
			}
		}

		// Omitted helpers already went through the server's fill and browser
		// conversion. Only repeat their defaults if restoration changed a source.
		if filledHelpers != nil && len(resolved.derivedIndexes) == 0 && !slices.ContainsFunc(now, func(path string) bool { return !filledHelpers[path] }) && restored.sameValues(values) {
			return collect(resolved, values, ""), nil
		}

		// A derived value can reveal another protected field. Resolve that
		// schema without replacing the original values needed if it stops deriving.
		currentValues := restored
		if len(derived) > 0 {
			currentValues = copyState(restored)
			for _, index := range resolved.derivedIndexes {
				entry := &resolved.entries[index]
				if value, ok := protected.derivedValue(entry); ok {
					if _, present := getPath(restored, entry.path); present {
						currentValues.Set(entry.path, value)
					}
				}
			}
		}
		current, err := f.tree(ctx, key, currentValues)
		if err != nil {
			return nil, err
		}
		for _, path := range now {
			if len(current.fieldsAt(path)) == 0 {
				delete(missing, path)
			} else if _, ok := getPath(restored, path); !ok {
				missing[path] = true
			}
		}
		// The next pass fills fallback defaults together, after restoring
		// their sources, instead of computing values it would discard.
		for _, path := range now {
			if len(current.fieldsAt(path)) > 0 {
				value, _ := getPath(restored, path)
				locked = append(locked, lockedValue{path: path, value: value, defaulted: missing[path]})
			}
		}
	}

	if browser {
		return nil, wire.InvalidArguments("state", localization.Get(ctx, "filament-forms::validation.form.protected_values"))
	}

	return nil, f.unstable(key)
}

func insidePaths(path string, roots map[string]bool) bool {
	if len(roots) == 0 {
		return false
	}
	for {
		if roots[path] {
			return true
		}
		index := strings.LastIndex(path, ".")
		if index < 0 {
			return false
		}
		path = path[:index]
	}
}

type initialValues struct {
	state          *FormState
	helpers        map[string]bool
	restoreMissing bool
}

// A schema callback can select even a literal default from the browser's draft.
func (e *entry) hasFixedDefault(ctx context.Context) bool {
	memo := memoOf(ctx)

	return (memo == nil || !memo.dynamicSurfaceSchema) && !e.fromDynamicSchema && e.field.fillUsing == nil &&
		(e.field.hasFixedItemDefaults || e.field.hasDefault && !e.field.fieldDefault.dynamic())
}

// initialValue follows record selectors through item ancestors, so protected
// values belong to the selected record even when browser item keys change.
func (f *formSettings) initialValue(ctx context.Context, key string, resolved *tree, initial *initialValues, state *FormState, path string) (any, bool, error) {
	if initial.state == nil {
		filled, err := f.filled(ctx, key)
		if err != nil {
			return nil, false, err
		}
		initial.state = copyState(filled)
		if !initial.restoreMissing {
			initial.state.dynamicInitialPaths = filled.dynamicInitialPaths
		}
		if f.persistence != nil {
			original, err := f.tree(ctx, key, initial.state)
			if err != nil {
				return nil, false, err
			}
			initial.helpers = original.plainLists()
		}
	}

	parts := strings.Split(path, ".")
	loaded := make([]string, 0, len(parts))
	for index := 0; index < len(parts); index++ {
		loaded = append(loaded, parts[index])
		prefix := strings.Join(parts[:index+1], ".")
		for _, fieldIndex := range resolved.fieldsAt(prefix) {
			fieldIndex = resolved.collectionSource(fieldIndex)
			identity := resolved.entries[fieldIndex].field.ItemIdentity()
			if identity == "" {
				continue
			}
			loadedPath := strings.Join(loaded, ".")
			mapped := f.persistence != nil && resolved.entries[fieldIndex].field.relationship != nil
			if index+1 == len(parts) {
				// The helper's initial list cannot restore a locked relationship.
				if mapped && initial.helpers[loadedPath] {
					return nil, false, nil
				}

				break
			}
			selector := state.Get(prefix + "." + parts[index+1] + "." + identity)
			if selector == nil {
				return nil, false, nil
			}
			// A type selects a schema, not a record. Only the original key can
			// retain a protected value, and only while its type still matches.
			if identity == "type" {
				if !sameSelector(initial.state.Get(loadedPath+"."+parts[index+1]+"."+identity), selector) {
					return nil, false, nil
				}

				break
			}
			value, present := getPath(initial.state, loadedPath)
			if mapped && (!present || initial.helpers[loadedPath]) {
				// Validation cannot use a new fill shaped by the browser's draft.
				if !initial.restoreMissing {
					return nil, false, nil
				}
				// The initial schema didn't include this collection. Refill just
				// that branch without trusting any of its browser values.
				fresh := collect(resolved, state, prefix)
				if _, err := f.fillMissing(ctx, key, fresh, true, nil, nil, nil); err != nil {
					return nil, false, err
				}
				value = fresh.Get(prefix)
				initial.state.Set(loadedPath, value)
				delete(initial.helpers, loadedPath)
			}
			items, _ := value.(Items)
			matched := ""
			for _, item := range items {
				if sameSelector(item.Values[identity], selector) {
					matched = item.Key
					break
				}
			}
			if matched == "" {
				return nil, false, wire.InvalidArguments(path, localization.Get(ctx, "filament-forms::validation.invalid_identifier"))
			}
			loaded = append(loaded, matched)
			index++

			break
		}
	}

	// The next fill pass resolves any newly revealed attribute under its
	// current owner, with browser item keys rather than the initial order.
	loadedPath := strings.Join(loaded, ".")
	value, ok := getPath(initial.state, loadedPath)
	// A genuinely new row can still use its own fixed field default.
	if ok && initial.state.isDynamicInitialPath(loadedPath) {
		return nil, true, nil
	}

	return value, ok, nil
}

// lockedValue is the state path of a field the user can't change, and the
// value it holds instead of the browser's.
type lockedValue struct {
	path      string
	value     any
	defaulted bool
}

// filled returns the form's initial values, as [formSettings.initialState] returns
// them, which a request loads once, however many times it needs them, as
// filling them may query the database.
func (f *formSettings) filled(ctx context.Context, key string) (*FormState, error) {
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

// changedState returns the changes to send and the full browser state to
// render. Locked fields normally keep the browser's value, except for derived
// fields and unavailable links. Server-hidden fields are omitted from both.
func (f *formSettings) changedState(ctx context.Context, key string, input map[string]any, after *FormState, render *rendering) (map[string]any, map[string]any, error) {
	resolved, err := f.tree(ctx, key, after)
	if err != nil {
		return nil, nil, err
	}

	// Through JSON, so each value the browser sent compares as it holds it.
	input, err = wire.Object(input)
	if err != nil {
		return nil, nil, fmt.Errorf("filament: the values sent to a method of the form %q: %w", key, err)
	}

	changes := map[string]any{}
	held := map[string]any{}
	var replaced []string

	shown, err := resolved.browserPaths(ctx, after)
	if err != nil {
		return nil, nil, err
	}

	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		field := entry.field

		isLocked, err := resolved.pathLocked(ctx, entry.path, after)
		if err != nil {
			return nil, nil, err
		}

		// The browser holds no value for a field hidden by a fixed value or
		// a callback, and gets none.
		if !shown.fields[entry.path] {
			continue
		}

		value := after.Get(entry.path)
		items, _ := value.(Items)

		if value, err = normalize(value); err != nil {
			return nil, nil, fmt.Errorf("filament: the values a method of the form %q changed: %w", key, err)
		}

		here := resolved.contextFor(ctx, index, after)

		if value, err = field.toBrowser(here, after, value); err != nil {
			return nil, nil, err
		}

		// Through JSON again, so the browser's value compares as it holds it.
		if value, err = normalize(field.flat(value)); err != nil {
			return nil, nil, err
		}
		held[entry.path] = value

		sent, wasSent := input[entry.path]
		if wasSent {
			// What the browser holds: a field with items holds a list of
			// their keys, which converting keeps only if they can key an
			// item. Anything else holds no items, which the browser gets.
			if _, isList := sent.([]any); isList && field.ItemSchema() != nil {
				if sent, err = field.toBrowser(here, after, sent); err != nil {
					return nil, nil, err
				}

				sent = field.flat(sent)
			}

			// Send the read-only marker together with the select's disabled
			// state. An editable select would submit null as an explicit clear.
			_, wasList := sent.([]any)
			_, isList := value.([]any)
			becameReadOnly := wasList && field.linksUnavailable
			if !reflect.DeepEqual(sent, value) && (!isLocked || field.deriveUsing != nil || becameReadOnly) {
				changes[entry.path] = value
				if becameReadOnly || sent == nil && isList && field.linkedKeys != nil {
					render.add(nil)
				}
			}
		} else {
			changes[entry.path] = value
		}

		if identity := field.ItemIdentity(); identity != "" {
			for _, item := range items {
				path := entry.path + "." + item.Key + "." + identity
				if _, ok := shown.selectors[path]; !ok {
					continue
				}
				value, err := normalize(item.Values[identity])
				if err != nil {
					return nil, nil, err
				}
				held[path] = value
				if sent, ok := input[path]; !ok || !reflect.DeepEqual(sent, value) {
					changes[path] = value
					replaced = append(replaced, entry.path+"."+item.Key+".")
				}
			}
		}
	}

	// Identity replacements are atomic in the browser, so their unchanged
	// descendants must accompany the usual delta too.
	for path, value := range held {
		if slices.ContainsFunc(replaced, func(prefix string) bool { return strings.HasPrefix(path, prefix) }) {
			changes[path] = value
		}
	}

	return changes, held, nil
}

// flat returns the form's state as the browser holds it: each field's, by
// state path, and a repeater's as its item keys in order, without the values
// of fields hidden by a fixed value or a callback, which the browser never
// shows, and which the server resets to their initial values anyway.
func flat(ctx context.Context, resolved *tree, state *FormState) (map[string]any, error) {
	shown, err := resolved.browserPaths(ctx, state)
	if err != nil {
		return nil, err
	}

	values := map[string]any{}

	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		if !shown.fields[entry.path] {
			continue
		}

		values[entry.path] = entry.field.flat(state.Get(entry.path))
		if identity := entry.field.ItemIdentity(); identity != "" {
			items, _ := state.Get(entry.path).(Items)
			for _, item := range items {
				path := entry.path + "." + item.Key + "." + identity
				if _, ok := shown.selectors[path]; ok {
					values[path] = cloneValue(item.Values[identity])
				}
			}
		}
	}

	return values, nil
}

// filledValues returns the values that [FormBase.FillUsing] loads for the
// form whose absolute key is key, with
// numbers as `json.Number`, so large IDs keep their digits.
func (f *formSettings) filledValues(ctx context.Context, key string) (map[string]any, error) {
	fillUsing := f.fillUsing
	if f.saveAction != nil {
		fillUsing = f.saveAction.fillUsing
		override := f.saveAction.fill != nil || fillUsing != nil
		// Pivot values come from the link, not from a field of the record.
		pivot := f.saveAction.resourceAction != nil && len(f.saveAction.resourceAction.pivotAttributes) != 0
		if f.persistence != nil && f.persistence.load != nil && (override || pivot || f.saveAction.mutateRecordDataUsing != nil || f.saveAction.replicate != nil) {
			// An override replaces the draft, not the evidence for conflict checks.
			values, err := f.persistence.load(newContext(ctx, nil))
			if err != nil || !override {
				return values, err
			}
		}
		if fillUsing == nil {
			return f.saveAction.fill, nil
		}
	}
	if fillUsing == nil {
		return nil, nil
	}

	value, err := fillUsing(newContext(ctx, nil))
	if err != nil {
		return nil, err
	}
	if f.schema != nil && f.schema.editsDraft {
		if draft, ok := value.(map[string]any); ok {
			return draft, nil
		}
	}

	values, err := wire.Object(value)
	if errors.Is(err, wire.ErrNotAnObject) {
		return nil, fmt.Errorf("filament: the values of the form %q aren't a JSON object", key)
	}

	if err != nil {
		return nil, fmt.Errorf("filament: encoding the values of the form %q: %w", key, err)
	}

	return values, nil
}

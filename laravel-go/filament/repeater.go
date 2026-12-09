package filamentlaravel

import (
	"crypto/rand"
	"slices"
	"strings"

	"go.laravel.com/web"
)

// Repeater is a list of items that each hold the same fields, which the user
// adds, deletes, duplicates and reorders.
//
// Each item has a key, which the server makes when the form fills or the
// user adds the item, and which follows the repeater's key and state path: a
// `name` field in the item `k3f9` of a `members` repeater has the state path
// `members.k3f9.name`. Callbacks inside an item read its fields with
// [Context.Get], such as ctx.Get("name"), and the fields beside the repeater
// with `../../`. In ctx.State, the repeater's value is its [Items]. The submit
// handler receives the items as a list in order, without their keys, and
// [Form.FillUsing] fills them from a list.
type Repeater struct {
	FieldBase[*Repeater]

	schema         []Component
	addLabel       Prop[string]
	recordIdentity bool
}

// The method names of a repeater, which change its items.
const (
	repeaterAdd       = "add"
	repeaterDelete    = "delete"
	repeaterDuplicate = "duplicate"
	repeaterReorder   = "reorder"
)

// NewRepeater returns a repeater for the form value name. Until
// [Repeater.Label] sets one, its label comes from the name.
func NewRepeater(name string) *Repeater {
	repeater := &Repeater{schema: []Component{}}
	repeater.FieldBase = NewFieldBase(repeater, "repeater", name)

	return repeater
}

// Schema sets the components inside each item.
func (r *Repeater) Schema(components []Component) *Repeater {
	r.schema = append([]Component{}, components...)

	return r
}

// AddLabel sets the label of the button that adds an item, which is
// "Add to" and the repeater's label until it's set: a string, a callback that
// works it out from ctx each time the form renders, such as from how many
// items there are, or an [Expression] the browser follows.
func (r *Repeater) AddLabel[V string | func(ctx *Context) (string, error) | Expression[string]](label V) *Repeater {
	r.addLabel = NewProp[string](label)

	return r
}

// ItemSchema returns the components inside each item, none until
// Schema sets them.
func (r *Repeater) ItemSchema() []Component { return r.schema }

// RecordIdentity carries each item's untrusted _record selector for an owned
// collection mapping. It does not load or save records. Record copying is disabled.
func (r *Repeater) RecordIdentity(enabled bool) *Repeater {
	r.recordIdentity = enabled
	return r
}

// ItemIdentity exposes the reserved selector for Relationship or RecordIdentity.
func (r *Repeater) ItemIdentity() string {
	if r.recordIdentity || r.relationship != nil {
		return "_record"
	}
	return ""
}

// Methods returns the methods that change the repeater's items, which the
// browser sends in turn with the form's other changes: add, delete and
// duplicate with `{ "item": key }`, and reorder with `{ "items": [keys] }`.
// An item that's gone, such as one deleted in another request, changes
// nothing, reorder puts the items it names first, in that order, and the
// others after them, as they were, and add and duplicate change nothing once
// the repeater holds its most items.
func (r *Repeater) Methods() map[string]Method {
	type item struct {
		Item string `json:"item"`
	}

	path := func(ctx *Context) string { return join(strings.Join(ctx.where.container, "."), r.name) }

	return map[string]Method{
		repeaterAdd: NewWriteMethod(func(ctx *Context, _ struct{}) (any, error) {
			items := itemsAt(ctx, path(ctx))

			if full, err := r.full(ctx, items); full || err != nil {
				return nil, err
			}

			ctx.State.Set(path(ctx), append(items, Item{Key: newItemKey(items), Values: map[string]any{}}))

			return nil, nil
		}),
		repeaterDelete: NewWriteMethod(func(ctx *Context, arguments item) (any, error) {
			items := itemsAt(ctx, path(ctx))

			index := slices.IndexFunc(items, func(found Item) bool { return found.Key == arguments.Item })
			if index >= 0 {
				ctx.State.Set(path(ctx), slices.Delete(items, index, index+1))
			}

			return nil, nil
		}),
		repeaterDuplicate: NewWriteMethod(func(ctx *Context, arguments item) (any, error) {
			if r.ItemIdentity() != "" {
				return nil, web.Errorf(403, "Forbidden")
			}
			items := itemsAt(ctx, path(ctx))

			index := slices.IndexFunc(items, func(found Item) bool { return found.Key == arguments.Item })
			if index < 0 {
				return nil, nil
			}

			if full, err := r.full(ctx, items); full || err != nil {
				return nil, err
			}

			values, _ := cloneValue(items[index].Values).(map[string]any)
			copied := Item{Key: newItemKey(items), Values: values}
			ctx.State.Set(path(ctx), slices.Insert(items, index+1, copied))

			return nil, nil
		}),
		repeaterReorder: NewWriteMethod(func(ctx *Context, arguments struct {
			Items []string `json:"items"`
		},
		) (any, error) {
			// One pass, since the browser decides how many keys it sends.
			items := itemsAt(ctx, path(ctx))
			reordered := make(Items, 0, len(items))
			positions := make(map[string]int, len(items))
			placed := make(map[string]bool, len(items))

			for index, item := range items {
				positions[item.Key] = index
			}

			for _, key := range arguments.Items {
				if index, ok := positions[key]; ok && !placed[key] {
					reordered = append(reordered, items[index])
					placed[key] = true
				}
			}

			for _, item := range items {
				if !placed[item.Key] {
					reordered = append(reordered, item)
				}
			}

			ctx.State.Set(path(ctx), reordered)

			return nil, nil
		}),
	}
}

// Props returns the label of the button that adds an item.
func (r *Repeater) Props(_ *Context, field ResolvedField) (any, error) {
	props := map[string]any{"addLabel": OrIfBlank(r.addLabel, "Add to "+field.ValidationLabel())}
	if r.ItemIdentity() != "" {
		props["duplicable"] = false
	}
	return props, nil
}

// full reports whether items are the most the repeater holds, by its
// MaxItems, which resolves without the form's state.
func (r *Repeater) full(ctx *Context, items Items) (bool, error) {
	maxItems, err := r.maxItems.resolve(ctx, nil)

	return len(items) >= maxItems, err
}

// itemsAt returns a copy of the items of the repeater at the state path path.
func itemsAt(ctx *Context, path string) Items {
	items, _ := ctx.State.Get(path).(Items)

	return slices.Clone(items)
}

// newItemKey returns a key for a new item that none of items has: eight
// random letters and digits.
func newItemKey(items Items) string {
	const digits = "0123456789abcdefghijklmnopqrstuvwxyz"

	for {
		key := []byte(rand.Text()[:8])
		for index, character := range key {
			key[index] = digits[int(character)%len(digits)]
		}

		if !slices.ContainsFunc(items, func(item Item) bool { return item.Key == string(key) }) {
			return string(key)
		}
	}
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

package filament

import (
	"cmp"
	"crypto/rand"
	"slices"
	"strings"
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
// [Form.WithFillUsing] fills them from a list.
type Repeater struct {
	FieldBase[*Repeater]

	schema   []Component
	addLabel prop[string]
}

// The method names of a repeater, which change its items.
const (
	repeaterAdd       = "add"
	repeaterDelete    = "delete"
	repeaterDuplicate = "duplicate"
	repeaterReorder   = "reorder"
)

// NewRepeater returns a repeater for the form value name. Until
// [Repeater.WithLabel] sets one, its label comes from the name.
func NewRepeater(name string) *Repeater {
	repeater := &Repeater{}
	repeater.FieldBase = NewFieldBase(repeater, "repeater", name)

	return repeater
}

// WithSchema sets the components inside each item.
func (r *Repeater) WithSchema(components ...Component) *Repeater {
	r.schema = slices.Clone(components)

	return r
}

// WithAddLabel sets the label of the button that adds an item, which is
// "Add to" and the repeater's label until it's set.
func (r *Repeater) WithAddLabel(label string) *Repeater {
	r.addLabel = fixed(label)

	return r
}

// WithAddLabelUsing works out the label of the button that adds an item from
// ctx each time the form renders, such as from how many items there are.
func (r *Repeater) WithAddLabelUsing(label func(ctx *Context) (string, error)) *Repeater {
	r.addLabel = using(label)

	return r
}

// ItemSchema returns the components inside each item.
func (r *Repeater) ItemSchema() []Component { return r.schema }

// Methods returns the methods that change the repeater's items, which the
// browser sends in turn with the form's other changes: add, delete and
// duplicate with `{ "item": key }`, and reorder with `{ "items": [keys] }`.
// An item that's gone, such as one deleted in another request, changes
// nothing, and reorder puts the items it names first, in that order, and the
// others after them, as they were.
func (r *Repeater) Methods() map[string]Method {
	type item struct {
		Item string `json:"item"`
	}

	path := func(ctx *Context) string { return join(strings.Join(ctx.where.container, "."), r.name) }

	return map[string]Method{
		repeaterAdd: NewWriteMethod(func(ctx *Context, _ struct{}) (any, error) {
			items := itemsAt(ctx, path(ctx))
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
			items := itemsAt(ctx, path(ctx))

			index := slices.IndexFunc(items, func(found Item) bool { return found.Key == arguments.Item })
			if index < 0 {
				return nil, nil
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
			items := itemsAt(ctx, path(ctx))
			reordered := make(Items, 0, len(items))

			for _, key := range arguments.Items {
				index := slices.IndexFunc(items, func(found Item) bool { return found.Key == key })
				if index >= 0 && !slices.ContainsFunc(reordered, func(found Item) bool { return found.Key == key }) {
					reordered = append(reordered, items[index])
				}
			}

			for _, item := range items {
				if !slices.ContainsFunc(reordered, func(found Item) bool { return found.Key == item.Key }) {
					reordered = append(reordered, item)
				}
			}

			ctx.State.Set(path(ctx), reordered)

			return nil, nil
		}),
	}
}

// Props returns the label of the button that adds an item.
func (r *Repeater) Props(ctx *Context, field ResolvedField) (any, error) {
	addLabel, err := r.addLabel.resolve(ctx, ctx.State)
	if err != nil {
		return nil, err
	}

	return map[string]any{"addLabel": cmp.Or(addLabel, "Add to "+field.ValidationLabel())}, nil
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

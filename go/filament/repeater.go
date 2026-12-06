package filament

import (
	"context"
	"crypto/rand"
	"fmt"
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
// [Form.WithFill] fills them from a list.
type Repeater struct {
	fieldBase[*Repeater]

	schema   []Component
	addLabel string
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
	repeater.fieldBase = newFieldBase(repeater, name)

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
	r.addLabel = label

	return r
}

func (r *Repeater) itemSchema() []Component { return r.schema }

// Key returns the repeater's key: [Repeater.WithKey]'s, or its name.
func (r *Repeater) Key() string { return r.fieldKey() }

// Methods returns the methods that change the repeater's items, which the
// browser sends in turn with the form's other changes: add, delete and
// duplicate with `{ "item": key }`, and reorder with `{ "items": [keys] }`,
// which must hold every item once.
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
			if index < 0 {
				return nil, unknownItem(arguments.Item)
			}

			ctx.State.Set(path(ctx), slices.Delete(items, index, index+1))

			return nil, nil
		}),
		repeaterDuplicate: NewWriteMethod(func(ctx *Context, arguments item) (any, error) {
			items := itemsAt(ctx, path(ctx))

			index := slices.IndexFunc(items, func(found Item) bool { return found.Key == arguments.Item })
			if index < 0 {
				return nil, unknownItem(arguments.Item)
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
				if index < 0 || slices.ContainsFunc(reordered, func(found Item) bool { return found.Key == key }) {
					break
				}

				reordered = append(reordered, items[index])
			}

			if len(arguments.Items) != len(items) || len(reordered) != len(items) {
				return nil, invalidArguments("arguments.items", "The items must hold each item once.")
			}

			ctx.State.Set(path(ctx), reordered)

			return nil, nil
		}),
	}
}

// itemsAt returns a copy of the items of the repeater at the state path path.
func itemsAt(ctx *Context, path string) Items {
	items, _ := ctx.State.Get(path).(Items)

	return slices.Clone(items)
}

func unknownItem(item string) error {
	return invalidArguments("arguments.item", fmt.Sprintf("The repeater has no item %q.", item))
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

// hydrate returns the skeleton of the items whose keys are in value, which
// their fields fill.
func (r *Repeater) hydrate(value any) any {
	seen := map[string]bool{}
	keys := slices.DeleteFunc(itemKeys(value), func(key string) bool {
		repeated := seen[key]
		seen[key] = true

		return repeated || !validItemKey(key)
	})

	return skeleton(keys)
}

func (r *Repeater) dehydrate(value any) any { return value }

func (r *Repeater) defaultValue() any { return Items{} }

// flat returns the item keys in order, as the browser holds them.
func (r *Repeater) flat(value any) any {
	keys := []any{}
	for _, key := range itemKeys(value) {
		keys = append(keys, key)
	}

	return keys
}

// validate requires an item when the repeater is required.
func (r *Repeater) validate(_ context.Context, value any, _ FormState, resolved resolvedField) (string, error) {
	items, ok := value.(Items)
	if !ok {
		return fmt.Sprintf("The %s field must be a list.", attribute(resolved.label)), nil
	}

	if len(items) == 0 && resolved.required {
		return fmt.Sprintf("The %s field is required.", attribute(resolved.label)), nil
	}

	return "", nil
}

// Node returns the repeater with its fixed settings, without its items.
func (r *Repeater) Node() Node {
	return Node{Type: "repeater", Props: r.props(resolvedField{
		path: r.name, hooks: r.afterUpdated != nil, label: r.label.value, helperText: r.helperText.value,
		required: r.required.value, disabled: r.disabled.value,
	})}
}

// Render returns the repeater with its settings for the form's values
// ctx.State. Its page renders its items.
func (r *Repeater) Render(ctx *Context) (Node, error) {
	resolved, err := r.resolve(ctx, ctx.State)
	if err != nil || resolved.hidden {
		return hiddenNode("repeater"), err
	}

	return Node{Type: "repeater", Props: r.props(resolved)}, nil
}

func (r *Repeater) props(resolved resolvedField) repeaterProps {
	addLabel := r.addLabel
	if addLabel == "" {
		addLabel = "Add to " + attribute(resolved.label)
	}

	return repeaterProps{
		AddLabel:          addLabel,
		AfterStateUpdated: r.hasHook(resolved),
		Disabled:          resolved.disabled,
		HelperText:        optionalText(resolved.helperText),
		Label:             resolved.label,
		Live:              r.liveProp(resolved),
		Name:              resolved.path,
		Required:          resolved.required,
	}
}

// repeaterProps are the props of a repeater, as `RepeaterFieldProps` in
// `ui/core/contract.ts` types them. Their fields are in the order of their
// keys, as a map's would be.
type repeaterProps struct {
	AddLabel          string      `json:"addLabel"`
	AfterStateUpdated bool        `json:"afterStateUpdated"`
	Disabled          bool        `json:"disabled"`
	HelperText        *string     `json:"helperText"`
	Label             string      `json:"label"`
	Live              *liveConfig `json:"live"`
	Name              string      `json:"name"`
	Required          bool        `json:"required"`
}

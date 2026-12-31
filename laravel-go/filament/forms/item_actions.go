package forms

import (
	"bytes"
	"context"
	"encoding/json"
	"maps"
	"slices"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// The names of the methods that change a field's items.
const (
	addOperation     = "add"
	deleteOperation  = "delete"
	cloneOperation   = "clone"
	reorderOperation = "reorder"
)

// itemCollection is a field embedding [filament.ItemsBase], whose items the
// methods here change.
type itemCollection interface {
	filament.Field
	Items(ctx *filament.Context) filament.Items
	SetItems(ctx *filament.Context, items filament.Items)
	ItemContext(ctx *filament.Context, key string) *filament.Context
	CheckDefaultItems(ctx *filament.Context, count int) error
}

// actionCustomizer customizes a default button with a callback, or restores
// the default with true.
type actionCustomizer interface {
	bool | func(*filament.Action) *filament.Action | func(ctx *filament.Context, action *filament.Action) (filament.Component, error)
}

// invalidActions holds a problem for each button customizer given a value it
// can't use, by the customizer's name.
type invalidActions map[string]string

func (i invalidActions) problems() []string {
	problems := make([]string, 0, len(i))
	for _, method := range slices.Sorted(maps.Keys(i)) {
		problems = append(problems, i[method])
	}

	return problems
}

// customizeItemAction binds configure to collection's button of operation,
// which method names. true restores the default button. false and a nil callback are
// startup problems, since settings such as Deletable(false) hide buttons. A
// field without items can customize only buttons that run in the browser.
func customizeItemAction[V actionCustomizer](collection filament.Field, problems *invalidActions, method, operation string, label *filament.Prop[string], configure V) {
	delete(*problems, method)
	invalid := func(problem string) {
		if *problems == nil {
			*problems = invalidActions{}
		}
		(*problems)[method] = "its " + method + " " + problem
	}

	var customize func(ctx context.Context, action any) (any, error)
	switch configure := any(configure).(type) {
	case bool:
		if !configure {
			invalid("is false: pass true to restore the default button, or hide it with a setting such as Deletable(false)")
		}
	case func(*filament.Action) *filament.Action:
		if configure == nil {
			invalid("callback is nil: pass true to restore the default button")

			break
		}
		customize = func(_ context.Context, action any) (any, error) {
			if replacement := configure(action.(*filament.Action)); replacement != nil {
				return replacement, nil
			}

			return nil, nil
		}
	case func(ctx *filament.Context, action *filament.Action) (filament.Component, error):
		if configure == nil {
			invalid("callback is nil: pass true to restore the default button")

			break
		}
		customize = func(ctx context.Context, action any) (any, error) {
			return configure(ctx.(*filament.Context), action.(*filament.Action))
		}
	}
	if owner, ok := collection.(interface {
		itemActionDefaults(string) func(*filament.Context, *filament.Action) error
	}); ok {
		if defaults := owner.itemActionDefaults(operation); defaults != nil {
			custom := customize
			customize = func(ctx context.Context, action any) (any, error) {
				if err := defaults(ctx.(*filament.Context), action.(*filament.Action)); err != nil || custom == nil {
					return nil, err
				}

				return custom(ctx, action)
			}
		}
	}
	fields.CollectionActionUsing(collection, operation, label, func() any { return filament.NewAction("button") }, customize)
}

// defaultItems is what a field with items starts with when the form has none.
type defaultItems struct {
	value any
	using func(ctx *filament.Context) (any, error)
	set   bool
}

func newDefaultItems(collection itemCollection, items any) defaultItems {
	using, dynamic := items.(func(*filament.Context) (any, error))
	fields.FixedItemDefaults(collection, !dynamic)
	if dynamic {
		return defaultItems{using: using, set: true}
	}

	return defaultItems{value: items, set: true}
}

// resolve checks how many items there are before the form copies them.
func (d defaultItems) resolve(ctx *filament.Context, collection itemCollection) (any, error) {
	value := d.value
	if d.using != nil {
		var err error
		value, err = d.using(ctx)
		if err != nil {
			return nil, err
		}
	}
	count, err := wire.ItemCount(value)
	if err != nil {
		return nil, err
	}
	if err := collection.CheckDefaultItems(ctx, count); err != nil {
		return nil, err
	}
	if d.using != nil {
		return value, nil
	}

	// Each form gets its own copy of the fixed items.
	encoded, err := json.Marshal(value)
	if err != nil {
		return nil, err
	}
	decoder := json.NewDecoder(bytes.NewReader(encoded))
	decoder.UseNumber()

	var decoded any

	return decoded, decoder.Decode(&decoded)
}

// itemArguments are the arguments of the delete and clone methods.
type itemArguments struct {
	Item     string          `json:"item"`
	Identity json.RawMessage `json:"identity,omitempty"`
}

// checkIdentity refuses an item that no longer holds the record it held when
// its confirmation opened.
func (a itemArguments) checkIdentity(ctx context.Context, collection itemCollection, current filament.Item) error {
	identity := collection.ItemIdentity()
	if identity == "" || a.Identity == nil {
		return nil
	}
	selector, err := json.Marshal(current.Values[identity])
	if err != nil {
		return err
	}
	if !slices.Equal(selector, a.Identity) {
		return wire.InvalidArguments("arguments", localization.Get(ctx, "filament-forms::validation.items.stale_confirmation"))
	}

	return nil
}

// addItemMethod adds an empty item, unless full reports that no more fit.
func addItemMethod(collection itemCollection, addable, addBetween filament.Prop[bool], full func(ctx *filament.Context, items filament.Items) (bool, error)) filament.Method {
	return filament.NewWriteMethod(func(ctx *filament.Context, arguments struct {
		After *string `json:"after"`
	},
	) (any, error) {
		items := collection.Items(ctx)

		if allowed, err := addable.Resolve(ctx); !allowed || err != nil {
			return nil, err
		}

		if arguments.After != nil {
			if allowed, err := addBetween.Resolve(ctx); !allowed || err != nil {
				return nil, err
			}
		}

		if full, err := full(ctx, items); full || err != nil {
			return nil, err
		}

		added := filament.Item{Key: items.NewKey(), Values: map[string]any{}}

		if arguments.After == nil {
			collection.SetItems(ctx, append(items, added))

			return nil, nil
		}

		if index := itemIndex(items, *arguments.After); index >= 0 {
			collection.SetItems(ctx, slices.Insert(items, index+1, added))
		}

		return nil, nil
	})
}

// deleteItemMethod removes an item. With keepsItem, deleting the last one leaves
// an empty item.
func deleteItemMethod(collection itemCollection, deletable filament.Prop[bool], keepsItem bool) filament.Method {
	return filament.NewWriteMethod(func(ctx *filament.Context, arguments itemArguments) (any, error) {
		items := collection.Items(ctx)

		index := itemIndex(items, arguments.Item)
		if index < 0 {
			return nil, nil
		}

		if err := arguments.checkIdentity(ctx, collection, items[index]); err != nil {
			return nil, err
		}
		if allowed, err := deletable.Resolve(collection.ItemContext(ctx, arguments.Item)); !allowed || err != nil {
			return nil, err
		}

		key := items.NewKey()
		items = slices.Delete(items, index, index+1)
		if keepsItem && len(items) == 0 {
			items = append(items, filament.Item{Key: key, Values: map[string]any{}})
		}
		collection.SetItems(ctx, items)

		return nil, nil
	})
}

func reorderItemsMethod(collection itemCollection, reorderable filament.Prop[bool]) filament.Method {
	return filament.NewWriteMethod(func(ctx *filament.Context, arguments struct {
		Items []string `json:"items"`
	},
	) (any, error) {
		if allowed, err := reorderable.Resolve(ctx); !allowed || err != nil {
			return nil, err
		}

		// One pass, since the browser decides how many keys it sends.
		items := collection.Items(ctx)
		reordered := make(filament.Items, 0, len(items))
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

		collection.SetItems(ctx, reordered)

		return nil, nil
	})
}

// itemIndex returns the index of the item key in items, or -1.
func itemIndex(items filament.Items, key string) int {
	return slices.IndexFunc(items, func(found filament.Item) bool { return found.Key == key })
}

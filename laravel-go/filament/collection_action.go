package filament

import (
	"fmt"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

type collectionButtons map[string]func(ctx *Context, owner, count int) (Component, error)

// ModifyCollectionActionUsing binds a custom button to a collection method. The
// supplied label for add or addBetween stays in the collection's scope.
func (r *CollectionBase[Self]) ModifyCollectionActionUsing[Button actionBuilder[Button], V func(Button) Button | func(ctx *Context, action Button) (Component, error)](operation string, label *Prop[string], newAction func(string) Button, configure V) Self {
	if configure == nil {
		delete(r.buttons, operation)

		return r.self
	}
	if r.buttons == nil {
		r.buttons = collectionButtons{}
	}
	r.buttons[operation] = func(ctx *Context, owner, count int) (Component, error) {
		action := newAction("button")
		base := action.actionBase()
		if label != nil {
			base.label = buttonLabel{label: *label, owner: owner, between: operation == "addBetween"}
		} else {
			base.Label(defaultLabel(operation))
			base.Link()
		}
		base.Disabled(operation == "moveUp" && ctx.ItemIndex() == 0 || operation == "moveDown" && ctx.ItemIndex() == count-1)
		item := ctx.ItemKey()
		base.Action(Method{writes: true, repeaterOperation: operation, call: func(ctx *Context, arguments map[string]any) (any, error) {
			if base.actionSchema != nil {
				arguments = ctx.mount
			}
			collection := &ctx.where.tree.entries[owner]
			if identity := collection.field.ItemIdentity(); identity != "" && item != "" {
				if captured, ok := arguments["identity"]; ok && !reflect.DeepEqual(captured, ctx.Get(identity)) {
					return nil, wire.InvalidArguments("arguments", "The item has changed. Open the confirmation again.")
				}
			}

			return collection.runButton(ctx.where.tree.contextFor(ctx, owner, ctx.State), operation, item)
		}})
		switch callback := any(configure).(type) {
		case func(Button) Button:
			var zero Button
			if replacement := callback(action); replacement != zero {
				return replacement, nil
			}
		case func(ctx *Context, action Button) (Component, error):
			if replacement, err := callback(ctx, action); replacement != nil || err != nil {
				return replacement, err
			}
		}

		return action, nil
	}

	return r.self
}

func (b collectionButtons) slots(owner int, item string, position, count int) []Component {
	operations := []string{"moveUp", "moveDown", "duplicate", "delete", "addBetween"}
	if item == "" {
		operations = []string{"add"}
	}
	var slots []Component
	for _, operation := range operations {
		configure := b[operation]
		if configure == nil {
			continue
		}
		button := &slot{name: operation + "Button"}
		button.ComponentBase = NewComponentBase(button)
		// A browser item can be named `addButton`, but cannot contain `@`.
		button.Key("@" + button.name).Schema(func(ctx *Context) ([]Component, error) {
			ctx.itemKey, ctx.itemIndex = item, position
			component, err := configure(ctx, owner, count)

			return []Component{component}, err
		})
		slots = append(slots, button)
	}

	return slots
}

type buttonLabel struct {
	label   Prop[string]
	owner   int
	between bool
}

func (b buttonLabel) resolveProp(ctx *Context) (any, *expressionNode, error) {
	scope := ctx.where.tree.contextFor(ctx, b.owner, ctx.State)
	if b.between {
		return OrIfBlank(b.label, "Insert between").resolveProp(scope)
	}
	text, err := ctx.where.tree.entries[b.owner].field.label.Resolve(scope)
	if err != nil {
		return nil, nil, err
	}

	return OrIfBlank(b.label, "Add to "+lcfirstPreservingAcronyms(text)).resolveProp(scope)
}

func (e *entry) runButton(ctx *Context, operation, item string) (bool, error) {
	before := ctx.State.Get(e.path)
	arguments := map[string]any{}
	switch operation {
	case "delete", "duplicate":
		arguments["item"] = item
	case "addBetween":
		operation = "add"
		arguments["after"] = item
	case "moveUp", "moveDown":
		keys := itemKeys(before)
		position := slices.Index(keys, item)
		destination := position - 1
		if operation == "moveDown" {
			destination = position + 1
		}
		if position < 0 || destination < 0 || destination >= len(keys) {
			return false, nil
		}
		keys[position], keys[destination] = keys[destination], keys[position]
		operation = "reorder"
		arguments["items"] = keys
	}
	method, ok := e.method(operation)
	if !ok || !method.writes {
		return false, fmt.Errorf("filament: a collection button requires a writing method %q", operation)
	}
	_, err := method.call(ctx, arguments)

	return !reflect.DeepEqual(before, ctx.State.Get(e.path)), err
}

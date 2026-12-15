package filament

import (
	"fmt"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

type collectionButtons map[string]func(ctx *Context, owner, count int) ([]Component, error)

// The buttons of a collection and of each item, in the order they appear.
var (
	collectionOperations = []string{"add", "collapseAll", "expandAll"}
	itemOperations       = []string{"reorder", "moveUp", "moveDown", "clone", "delete", "collapse", "expand", "addBetween", extraItemActions}
	// browserOperations happen in the browser, which never calls their handler.
	browserOperations = []string{"collapse", "expand", "collapseAll", "expandAll"}
)

const extraItemActions = "extraItemActions"

// actionLabels are the default labels of the buttons besides add.
var actionLabels = map[string]string{
	"addBetween": "Insert between", "clone": "Clone", "delete": "Delete", "reorder": "Move", "moveUp": "Move up", "moveDown": "Move down",
	"collapse": "Collapse", "expand": "Expand", "collapseAll": "Collapse all", "expandAll": "Expand all",
}

// CollectionActionUsing binds a custom button to a collection method, or
// restores the default with a nil configure. The developer's label for add or
// addBetween stays in the collection's scope, falls back to the default label
// when blank, and configure's label wins over it.
func (r *CollectionBase[Self]) CollectionActionUsing[Button actionBuilder[Button], V func(Button) Button | func(ctx *Context, action Button) (Component, error)](operation string, label *Prop[string], newAction func(string) Button, configure V) Self {
	if configure == nil {
		delete(r.buttons, operation)

		return r.self
	}
	if r.buttons == nil {
		r.buttons = collectionButtons{}
	}
	r.buttons[operation] = func(ctx *Context, owner, count int) ([]Component, error) {
		action := newAction("button")
		base := action.actionBase()
		item := ctx.ItemKey()
		if label != nil {
			base.label = buttonLabel{label: *label, owner: owner, between: operation == "addBetween"}
		} else {
			base.Label(actionLabels[operation])
		}
		if item != "" && operation != "addBetween" {
			base.Link()
		}

		if slices.Contains(browserOperations, operation) {
			base.Action(Method{writes: true, repeaterOperation: operation, call: func(*Context, map[string]any) (any, error) { return false, nil }})
		} else {
			base.Disabled(operation == "moveUp" && ctx.ItemIndex() == 0 || operation == "moveDown" && ctx.ItemIndex() == count-1)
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

				return collection.runButton(ctx.where.tree.contextFor(ctx, owner, ctx.State), operation, item, arguments)
			}})
		}

		switch callback := any(configure).(type) {
		case func(Button) Button:
			var zero Button
			if replacement := callback(action); replacement != zero {
				return []Component{replacement}, nil
			}
		case func(ctx *Context, action Button) (Component, error):
			if replacement, err := callback(ctx, action); replacement != nil || err != nil {
				return []Component{replacement}, err
			}
		}

		return []Component{action}, nil
	}

	return r.self
}

// ExtraItemActionsUsing adds actions to each item, which resolve and run in
// the item and use link presentation, or removes them with nil.
func (r *CollectionBase[Self]) ExtraItemActionsUsing(resolve func(ctx *Context) ([]Component, error)) Self {
	if resolve == nil {
		delete(r.buttons, extraItemActions)

		return r.self
	}
	if r.buttons == nil {
		r.buttons = collectionButtons{}
	}
	r.buttons[extraItemActions] = func(ctx *Context, _, _ int) ([]Component, error) {
		return resolve(ctx)
	}

	return r.self
}

func (b collectionButtons) slots(owner int, item string, position, count int) []Component {
	operations := itemOperations
	if item == "" {
		operations = collectionOperations
	}
	var slots []Component
	for _, operation := range operations {
		configure := b[operation]
		if configure == nil {
			continue
		}
		button := &slot{name: operation}
		if operation != extraItemActions {
			button.name += "Button"
		}
		button.ComponentBase = NewComponentBase(button)
		// A browser item can be named `addButton`, but cannot contain `@`.
		button.Key("@" + button.name).Schema(func(ctx *Context) ([]Component, error) {
			ctx.itemKey, ctx.itemIndex = item, position

			return configure(ctx, owner, count)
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
		return OrIfBlank(b.label, actionLabels["addBetween"]).resolveProp(scope)
	}
	text, err := ctx.where.tree.entries[b.owner].field.label.Resolve(scope)
	if err != nil {
		return nil, nil, err
	}

	return OrIfBlank(b.label, "Add to "+lcfirstPreservingAcronyms(text)).resolveProp(scope)
}

func (e *entry) runButton(ctx *Context, operation, item string, buttonArguments map[string]any) (bool, error) {
	before := ctx.State.Get(e.path)
	arguments := map[string]any{}
	switch operation {
	case "delete", "clone":
		arguments["item"] = item
	case "addBetween":
		operation = "add"
		arguments["after"] = item
	case "reorder":
		arguments["items"] = buttonArguments["items"]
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

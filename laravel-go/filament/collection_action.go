package filament

import (
	"context"
	"fmt"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

type collectionButtons map[string]func(ctx *Context, owner, count int) ([]Component, error)

// The buttons of a collection and of each item, in the order they appear.
var (
	collectionOperations = []string{"add", "collapseAll", "expandAll", "selectAll", "deselectAll"}
	itemOperations       = []string{"reorder", "moveUp", "moveDown", "clone", "delete", "collapse", "expand", "addBetween", extraItemActions, "edit"}
	// browserOperations happen in the browser, which never calls their handler.
	browserOperations = []string{"collapse", "expand", "collapseAll", "expandAll", "selectAll", "deselectAll"}
	// linkOperations are a field's bulk toggles, which sit among its options as small links.
	linkOperations = []string{"selectAll", "deselectAll"}
)

const extraItemActions = "extraItemActions"

// actionLabels are the default labels of the buttons besides add.
var actionLabels = map[string]string{
	"addBetween": "add_between", "edit": "edit", "clone": "clone", "delete": "delete", "reorder": "reorder", "moveUp": "move_up", "moveDown": "move_down",
	"collapse": "collapse", "expand": "expand", "collapseAll": "collapse_all", "expandAll": "expand_all",
	"selectAll": "select_all", "deselectAll": "deselect_all",
}

// collectionButton is an action a collection configures as one of its
// built-in buttons, whatever the action's concrete type.
type collectionButton interface {
	Component
	asCollectionButton(label anyProp, defaultLabel string, itemOperation string, disabled bool, handler func(button collectionButton) Method)
	hasActionSchema() bool
}

// asCollectionButton configures a built-in button. itemOperation names the
// operation of an item's own button, or is empty for any other.
func (a *ActionBase[Self]) asCollectionButton(label anyProp, defaultLabel string, itemOperation string, disabled bool, handler func(button collectionButton) Method) {
	if label != nil {
		a.label = label
	} else {
		a.Label(defaultLabel)
	}
	// Customizations start from the look of the item's built-in buttons, which
	// show the item's default icon. A trigger they set wins.
	if itemOperation != "" {
		color := ColorGray
		if itemOperation == "delete" {
			color = ColorDanger
		}
		a.Color(color)
		a.DefaultTrigger((&Button{}).Outlined(itemOperation != "reorder").HiddenLabel(true))
	}
	a.Disabled(disabled)
	a.Action(handler(any(a.self).(collectionButton)))
}

func (a *ActionBase[Self]) hasActionSchema() bool { return a.actionSchema != nil }

// collectionActionUsing binds a custom button to a collection method, or
// restores the default with a nil configure, which returns nil to keep the
// supplied action. The developer's label stays in the collection's scope,
// falls back to the default label when blank, and configure's label wins over
// it. A field without items can only bind operations that run in the browser.
func (r *FieldBase[Self]) collectionActionUsing(operation string, label *Prop[string], newAction func() collectionButton, configure func(ctx *Context, action Component) (Component, error)) {
	if configure == nil {
		delete(r.buttons, operation)

		return
	}
	if r.buttons == nil {
		r.buttons = collectionButtons{}
	}
	prefix := "filament-forms::components." + strings.ReplaceAll(r.kind, "-", "_") + ".actions."
	r.buttons[operation] = func(ctx *Context, owner, count int) ([]Component, error) {
		action := newAction()
		item := ctx.ItemKey()
		var custom anyProp
		if label != nil {
			custom = buttonLabel{label: *label, owner: owner, operation: operation, prefix: prefix}
		}
		browser := slices.Contains(browserOperations, operation)
		disabled := !browser && (operation == "moveUp" && ctx.ItemIndex() == 0 || operation == "moveDown" && ctx.ItemIndex() == count-1)
		itemOperation := ""
		if item != "" && operation != "addBetween" {
			itemOperation = operation
		}
		action.asCollectionButton(custom, localization.Get(ctx, prefix+actionLabels[operation]+".label"), itemOperation, disabled, func(button collectionButton) Method {
			if browser {
				return Method{writes: true, repeaterOperation: operation, call: func(*Context, map[string]any) (any, error) { return false, nil }}
			}

			return Method{writes: true, repeaterOperation: operation, call: func(ctx *Context, arguments map[string]any) (any, error) {
				if button.hasActionSchema() {
					arguments = ctx.mount
				}
				collection := &ctx.where.tree.entries[owner]
				if identity := collection.field.ItemIdentity(); identity != "" && item != "" {
					if captured, ok := arguments["identity"]; ok && !reflect.DeepEqual(captured, ctx.Get(identity)) {
						return nil, wire.InvalidArguments("arguments", localization.Get(ctx, "filament-forms::validation.items.stale_confirmation"))
					}
				}

				return collection.runButton(ctx.where.tree.contextFor(ctx, owner, ctx.State), operation, item, arguments)
			}}
		})

		if replacement, err := configure(ctx, action); replacement != nil || err != nil {
			return []Component{replacement}, err
		}

		return []Component{action}, nil
	}
}

func init() {
	fields.DraftAction = func(button any, operation string, schema func(context.Context) (any, error), save func(context.Context, map[string]any) (any, error)) {
		action := button.(*Action)
		if schema != nil {
			action.Schema(func(ctx *Context) (*Schema, error) {
				resolved, err := schema(ctx)
				if err != nil {
					return nil, err
				}
				draft := resolved.(*Schema).snapshot().LazyLoaded(false)
				draft.editsDraft = true

				return draft, nil
			})
		}
		action.Action(Method{writes: true, repeaterOperation: operation, call: func(ctx *Context, data map[string]any) (any, error) {
			if action.actionSchema == nil {
				// Direct action arguments are not validated draft fields.
				data = map[string]any{}
			}

			return save(ctx, data)
		}})
	}

	fields.CollectionActionUsing = func(collection any, operation string, label any, newAction func() any, configure func(ctx context.Context, action any) (any, error)) {
		var configured func(*Context, Component) (Component, error)
		if configure != nil {
			configured = func(ctx *Context, action Component) (Component, error) {
				replacement, err := configure(ctx, action)
				component, _ := replacement.(Component)

				return component, err
			}
		}
		text, _ := label.(*Prop[string])
		collection.(interface {
			collectionActionUsing(string, *Prop[string], func() collectionButton, func(*Context, Component) (Component, error))
		}).collectionActionUsing(operation, text, func() collectionButton { return newAction().(collectionButton) }, configured)
	}
}

// ExtraItemActionsUsing adds actions to each item, which resolve and run in
// the item and use link presentation, or removes them with nil.
func (r *ItemsBase[Self]) ExtraItemActionsUsing(resolve func(ctx *Context) ([]Component, error)) Self {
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
		if slices.Contains(linkOperations, operation) {
			button.smallTriggers()
		}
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
	label     Prop[string]
	owner     int
	operation string
	prefix    string
}

func (b buttonLabel) resolveProp(ctx *Context) (any, *expressionNode, error) {
	scope := ctx.where.tree.contextFor(ctx, b.owner, ctx.State)
	if fallback, fixed := actionLabels[b.operation]; fixed {
		return OrIfBlank(b.label.localized(ctx), localization.Get(ctx, b.prefix+fallback+".label")).resolveProp(scope)
	}
	text, err := ctx.where.tree.entries[b.owner].field.label.Resolve(scope)
	if err != nil {
		return nil, nil, err
	}

	return OrIfBlank(b.label.localized(ctx), localization.Get(ctx, b.prefix+"add.label", "label", lcfirstPreservingAcronyms(text))).resolveProp(scope)
}

func (e *entry) runButton(ctx *Context, operation, item string, buttonArguments map[string]any) (bool, error) {
	before := ctx.State.Get(e.path)
	arguments := map[string]any{}
	// A move can pass hidden blocks. Use the browser's resulting order when
	// provided rather than swapping adjacent keys in the unfiltered list.
	if _, supplied := buttonArguments["items"]; supplied && (operation == "moveUp" || operation == "moveDown") && e.field.ItemIdentity() == "type" {
		operation = "reorder"
	}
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

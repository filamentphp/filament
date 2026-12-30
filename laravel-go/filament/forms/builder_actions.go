package forms

import (
	"context"
	"slices"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
)

// ExtraItemActions adds links to each item's header. A later declaration
// replaces a same-named action without changing its position.
func (b *Builder) ExtraItemActions[V itemActionList](extra V) *Builder {
	resolve := itemActionLinks(extra)
	if resolve == nil {
		return b
	}
	b.extraItemActions = append(b.extraItemActions, resolve)

	return b.ExtraItemActionsUsing(func(ctx *filament.Context) ([]filament.Component, error) {
		var actions []filament.Component
		positions := map[string]int{}
		for _, resolve := range b.extraItemActions {
			links, err := resolve(ctx)
			if err != nil {
				return nil, err
			}
			for _, link := range links {
				name := link.(*filament.Action).GetKey()
				if index, exists := positions[name]; exists {
					actions[index] = link
				} else {
					positions[name] = len(actions)
					actions = append(actions, link)
				}
			}
		}

		return actions, nil
	})
}

// Methods shares the repeater's item operations. Adding a block goes through
// the picker action so it can open the selected block's editor first.
func (b *Builder) Methods() map[string]filament.Method {
	return b.itemMethods(b.reorderable, b.itemGuard(b.deletable, false), b.itemGuard(b.cloneable, true))
}

func (b *Builder) itemGuard(allowed filament.Prop[bool], cloning bool) filament.Prop[bool] {
	return filament.NewProp[bool](func(ctx *filament.Context) (bool, error) {
		if ok, err := allowed.Resolve(ctx); !ok || err != nil {
			return false, err
		}
		owner := b.CollectionContext(ctx)
		block, err := b.block(owner, ctx.String("type"))
		if err != nil {
			return false, err
		}
		if visible, err := block.visible(owner); !visible || err != nil {
			return false, err
		}
		if cloning {
			full, err := block.full(owner, b.Items(owner))

			return !full, err
		}

		return true, nil
	})
}

func (b *Builder) itemActionDefaults(operation string) func(*filament.Context, *filament.Action) error {
	if operation != addOperation && operation != "addBetween" && operation != "edit" {
		return nil
	}
	editing := operation == "edit"
	if previews, fixed := b.blockPreviews.Value(); editing && fixed && !previews {
		return nil
	}

	return func(ctx *filament.Context, action *filament.Action) error {
		item := ctx.ItemKey()
		owner := b.CollectionContext(ctx)
		previews, err := b.blockPreviews.Resolve(owner)
		if err != nil {
			return err
		}
		if editing && !previews {
			action.Hidden(true)

			return nil
		}
		var schema func(context.Context) (any, error)
		if previews {
			label, err := b.GetLabel(owner)
			if err != nil {
				return err
			}
			name, submit := operation, "add"
			if operation == "addBetween" {
				name = "add_between"
			}
			if editing {
				submit = "save"
				action.FillForm(func(ctx *filament.Context) (any, error) { return ctx.Get("data"), nil })
			}
			prefix := builderTranslations + "actions." + name + ".modal."
			action.Modal(schemas.NewModal().Lazy(true).
				Heading(localization.Get(ctx, prefix+"heading", "label", label)).
				SubmitActionLabel(localization.Get(ctx, prefix+"actions."+submit+".label")))
			schema = func(current context.Context) (any, error) {
				ctx := current.(*filament.Context)
				block, err := b.actionBlock(ctx, item, editing)
				if err != nil {
					return nil, err
				}
				if !editing {
					// The insertion anchor is not the new block. Use a key that
					// cannot occur in browser state while keeping parent paths.
					ctx = b.ItemContext(b.CollectionContext(ctx), "@new")
				}

				return block.getSchema(ctx.Inside("data"))
			}
		}
		method := operation
		if editing {
			method = ""
		}
		fields.DraftAction(action, method, schema, func(current context.Context, data map[string]any) (any, error) {
			ctx := current.(*filament.Context)
			block, err := b.actionBlock(ctx, item, editing)
			if err != nil {
				return nil, err
			}
			owner := b.CollectionContext(ctx)
			items := b.Items(owner)
			values := map[string]any{"type": block.name, "data": data}
			if editing {
				items[itemIndex(items, item)].Values = values
			} else {
				position := len(items)
				if item != "" {
					position = itemIndex(items, item) + 1
				}
				items = slices.Insert(items, position, filament.Item{Key: items.NewKey(), Values: values})
			}
			b.SetItems(owner, items)

			return true, nil
		})

		return nil
	}
}

// Recheck the target and permissions both when opening the modal and when saving.
func (b *Builder) actionBlock(ctx *filament.Context, item string, editing bool) (*BuilderBlock, error) {
	owner := b.CollectionContext(ctx)
	items := b.Items(owner)
	arguments := ctx.MountArguments()
	name, _ := arguments["block"].(string)
	if item != "" {
		index := itemIndex(items, item)
		if index < 0 || arguments["identity"] != items[index].Values["type"] {
			return nil, wire.InvalidArguments("arguments", localization.Get(ctx, "filament-forms::validation.items.stale_action"))
		}
		if editing {
			name = arguments["identity"].(string)
		}
	}
	block, err := b.block(owner, name)
	if err != nil {
		return nil, err
	}
	if visible, err := block.visible(owner); err != nil {
		return nil, err
	} else if !visible {
		return nil, auth.Allow(false)
	}
	if editing {
		return block, nil
	}
	for _, condition := range []filament.Prop[bool]{b.addable, b.addBetween} {
		if allowed, err := condition.Resolve(owner); err != nil {
			return nil, err
		} else if !allowed {
			return nil, auth.Allow(false)
		}
		if item == "" {
			break
		}
	}
	if maximum, err := b.itemCount.max.Resolve(owner); err != nil {
		return nil, err
	} else if maximum > 0 && len(items) >= maximum {
		return nil, auth.Allow(false)
	}
	if full, err := block.full(owner, items); err != nil {
		return nil, err
	} else if full {
		return nil, auth.Allow(false)
	}
	if full, err := b.ItemsFull(owner, items); err != nil {
		return nil, err
	} else if full {
		label, err := b.GetLabel(owner)
		if err != nil {
			return nil, err
		}

		return nil, wire.InvalidArguments("state", localization.Get(ctx, "filament-forms::validation.items.max", "attribute", label, "max", len(items)))
	}

	return block, nil
}

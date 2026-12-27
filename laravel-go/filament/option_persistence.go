package filament

import (
	"context"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"go.laravel.com/db"
)

func init() {
	fields.BindOption = func(action, persistence, resolve, selected any) {
		persistence.(interface{ bindOption(*Action, any, any) }).bindOption(action.(*Action), resolve, selected)
	}
}

func (p *ModelPersistence[T]) bindOption(action *Action, resolve, selected any) {
	lookup := resolve.(func(*Context, bool) (*T, error))
	selectRecord := selected.(func(*Context, *T) error)
	// The action owns create/update authorization. Keep this root independent
	// of the parent form's state, subject and edit snapshot.
	mapping := func(ctx *Context) (*ModelPersistence[T], *Context) {
		local := *p
		local.root = true
		local.schema = ctx.actionFields
		local.authorize = func(*Context, PersistenceOperation) error {
			if action.authorize != nil {
				return action.authorize(ctx.Clone())
			}

			return nil
		}
		here := newContext(context.WithValue(ctx.Context, editLockKey{}, (*editTransaction)(nil)), nil)

		return &local, rootPersistenceContext(here)
	}
	if lookup != nil {
		action.FillForm(func(ctx *Context) (map[string]any, error) {
			record, err := lookup(ctx, false)
			if err != nil {
				return nil, err
			}
			local, here := mapping(ctx)

			return local.load(here, record)
		})
	}
	action.Action(Method{writes: true, persistsForm: true, call: func(ctx *Context, data map[string]any) (any, error) {
		return nil, db.Transaction(ctx, func(transaction context.Context) error {
			owner := *ctx
			owner.Context = transaction
			var record *T
			if lookup != nil {
				var err error
				record, err = lookup(&owner, true)
				if err != nil {
					return err
				}
			}
			local, here := mapping(&owner)
			saved, err := local.write(here, record, NewFormState(data), createRecord[T])
			if err != nil {
				return err
			}

			return selectRecord(&owner, saved)
		})
	}})
}

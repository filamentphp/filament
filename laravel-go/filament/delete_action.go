package filament

import (
	"context"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/model"
)

// NewDeleteAction deletes the current resource record after confirmation.
func NewDeleteAction() *Action {
	action := NewAction("delete").Label(translated("filament-actions::delete.single.label")).Color(ColorDanger).KeyBindings("mod+d").
		RequiresConfirmation(true).SuccessNotificationTitle(translated("filament-actions::delete.single.notifications.deleted.title")).
		Modal(func(modal *Modal) {
			modal.Icon(HeroiconOutlinedTrash)
			modal.defaultSubmitActionLabel = "filament-actions::delete.single.modal.actions.delete.label"
		})
	action.requiresRecordLock = true
	action.resourceAction = &resourceAction{
		failure: "filament-actions::delete.single.failure",
		builtIn: "actions.NewDeleteAction",
		ability: abilityDelete,
	}

	return action
}

func (r *modelRecords[T]) bindDelete(template *Action) registeredAction {
	action := template.resourceAction
	action.heading = NewProp[string](func(ctx *Context) (string, error) {
		return localization.Get(ctx, "filament-actions::delete.single.modal.heading", "label", r.singularLabel()), nil
	})
	action.defaults = func(ctx *Context, props map[string]any) error {
		if ctx.where.inMenu {
			props["icon"] = HeroiconTrash
		}
		if action.parent != nil || r.host == nil {
			return nil
		}

		return r.host.deleteDefaults(ctx, props)
	}
	using, ok := action.using.(func(*Context, *T) error)
	if !ok && action.using != nil {
		panic("filament: Using must match the resource's model type")
	}

	authorizeRecord, ok := action.authorizeRecord.(func(context.Context, *T) error)
	if !ok && action.authorizeRecord != nil {
		panic("filament: AuthorizeIndividualRecords must match the table's model type")
	}

	return r.bindResourceAction(template, func(ctx context.Context, record *T) error {
		if authorizeRecord != nil {
			return authorizeRecord(ctx, record)
		}
		if r.host == nil {
			return nil
		}

		return r.host.AuthorizeDelete(ctx, record)
	}, Method{writes: true, call: func(ctx *Context, _ map[string]any) (any, error) {
		record := ctx.subject.instance.(*T)
		if action.source != nil {
			here, err := action.source.sourceContext(ctx)
			if err != nil {
				return nil, err
			}

			return nil, action.source.source.delete(here, any(record).(*Record))
		}
		var err error
		if using != nil {
			err = using(ctx, record)
		} else {
			// tenantquery:allow model.Delete: The resource locked this record in the verified tenant scope before authorizing deletion.
			err = model.Delete(ctx, record)
		}
		if err != nil || action.parent == nil {
			return nil, err
		}

		return checkRelationshipOwnership(func() error { return action.parent.check(ctx, nil, true) }), nil
	}})
}

func (r *Resource[T]) deleteDefaults(ctx *Context, props map[string]any) error {
	key := r.pageRecordKey(ctx)
	if _, configured := props["successRedirectUrl"]; configured || key == "" || !strings.HasPrefix(ctx.where.key, "headerActions.") {
		return nil
	}
	actual, err := resourceRouteKey(ctx.subjectInstance(), "")
	if err != nil || key != actual {
		return err
	}
	if r.HasPage("index") {
		props["successRedirectUrl"], err = r.URL().Absolute(false).Build(ctx)
	} else {
		props["successRedirectUrl"] = memoOf(ctx).panel.requestPath(ctx)
	}

	return err
}

package filament

import (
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
		bind: func(source ActionSource, template *Action) registeredAction {
			resource, ok := source.(interface {
				bindDelete(*Action) registeredAction
			})
			if !ok {
				panic("filament: register a delete action on a resource")
			}

			return resource.bindDelete(template)
		},
	}

	return action
}

func (r *Resource[T]) bindDelete(template *Action) registeredAction {
	action := template.resourceAction
	action.heading = NewProp[string](func(ctx *Context) (string, error) {
		return localization.Get(ctx, "filament-actions::delete.single.modal.heading", "label", r.singularLabel()), nil
	})
	action.defaults = r.deleteDefaults
	using, ok := action.using.(func(*Context, *T) error)
	if !ok && action.using != nil {
		panic("filament: Using must match the resource's model type")
	}

	return r.bindResourceAction(template, r.AuthorizeDelete, Method{writes: true, call: func(ctx *Context, _ map[string]any) (any, error) {
		record := ctx.subject.instance.(*T)
		if r.source != nil {
			here, err := r.sourceContext(ctx)
			if err != nil {
				return nil, err
			}

			return nil, r.source.delete(here, any(record).(*Record))
		}
		if using != nil {
			return nil, using(ctx, record)
		}

		// tenantquery:allow model.Delete: The resource locked this record in the verified tenant scope before authorizing deletion.
		return nil, model.Delete(ctx, record)
	}})
}

func (r *Resource[T]) deleteDefaults(ctx *Context, props map[string]any) error {
	if ctx.where.inMenu {
		props["icon"] = HeroiconTrash
	}
	key := r.pageRecordKey(ctx)
	if _, configured := props["successRedirectUrl"]; configured || key == "" {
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

package filament

import (
	"fmt"
	"reflect"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
)

// NewEditAction opens the resource's form to edit the current record.
func NewEditAction() *Action {
	action := NewAction("edit").Label(translated("filament-actions::edit.single.label")).
		SuccessNotificationTitle(translated("filament-actions::edit.single.notifications.saved.title")).
		Icon(func(ctx *Context) (string, error) {
			if ctx.where.inMenu {
				return HeroiconPencilSquare, nil
			}

			return "", nil
		})
	action.save = &saveSettings{}
	action.requiresRecordLock = true
	action.resourceAction = &resourceAction{
		failure: "filament-actions::edit.single.notifications.failed.title",
		builtIn: "actions.NewEditAction",
		ability: abilityEdit,
		bind: func(source ActionSource, template *Action) registeredAction {
			resource, ok := source.(interface {
				bindEdit(*Action) registeredAction
			})
			if !ok {
				panic("filament: register an edit action on a resource")
			}

			return resource.bindEdit(template)
		},
	}

	return action
}

// MutateRecordDataUsing changes the values shown by an edit or view action.
func (a *Action) MutateRecordDataUsing(mutate func(*Context, map[string]any) (map[string]any, error)) *Action {
	if a.resourceAction == nil || a.resourceAction.ability != abilityEdit && !a.isView() {
		panic("filament: MutateRecordDataUsing requires an edit or view action")
	}
	a.mutateRecordDataUsing = mutate

	return a
}

// WithoutMutateRecordDataUsing restores the original record values.
func (a *Action) WithoutMutateRecordDataUsing() *Action {
	return a.MutateRecordDataUsing(nil)
}

func (r *Resource[T]) bindEdit(template *Action) registeredAction {
	if template.approval != nil {
		panic("filament: edit actions cannot use RequiresApproval")
	}

	template.resourceAction.heading = NewProp[string](func(ctx *Context) (string, error) {
		label := r.titleCaseSingularLabel()
		if record, ok := ctx.subjectInstance().(*T); ok && record != nil && r.titleAttribute != "" {
			allowed, err := r.canReadFormAttribute(ctx, r.titleAttribute)
			if err != nil {
				return "", err
			}
			if allowed {
				field, err := persistenceColumn[T](r.titleAttribute)
				if err != nil {
					return "", err
				}
				value := reflect.Indirect(field.Value(reflect.ValueOf(record).Elem()))
				if value.IsValid() && strings.TrimSpace(fmt.Sprint(value.Interface())) != "" {
					label = fmt.Sprint(value.Interface())
				}
			}
		}

		return localization.Get(ctx, "filament-actions::edit.single.modal.heading", "label", label), nil
	})

	return r.bindSave(template)
}

// A table's inferred columns don't restrict a form's own field mappings.
func (r *Resource[T]) canReadFormAttribute(ctx *Context, column string) (bool, error) {
	field, err := persistenceColumn[T](column)
	if err != nil || visibleColumnType(reflect.TypeFor[T](), field) == nil {
		return false, nil
	}
	if r.attributes == nil {
		return true, nil
	}
	attributes, err := r.readableAttributes(ctx, []string{column})
	if err != nil || len(attributes) == 0 {
		return false, err
	}

	return resourceAllowed(attributes[0].ViewAuthorization(ctx, ctx.subjectInstance()))
}

func (a *ActionBase[Self]) bindActionSubject(ctx *Context, address string) (*Context, error) {
	refresh := a.resourceAction != nil && (a.resourceAction.ability == abilityEdit || a.resourceAction.ability == abilityRelationship || a.isView())
	if ctx.subject == nil && a.subject.set || ctx.subject != nil && (!refresh || ctx.subject.explicitConnection) {
		return ctx, nil
	}
	bound, err := (subjectSetting{set: true, value: a.pageSubject()}).context(ctx, address)
	if err != nil {
		return nil, err
	}
	if ctx.subject != nil {
		// Refresh the existing scope rather than making the stale record its parent.
		bound.subject.parent = ctx.subject.parent
	}

	return bound, nil
}

func (a *Action) editSubject(owner *Context) *Subject {
	subject := *a.pageSubject()
	subject.resolve = func(ctx *Context) (any, error) {
		if owner != nil {
			return owner.subjectInstance(), nil
		}
		bound, err := a.subject.context(ctx, a.GetKey()+"/subject")
		if err != nil {
			return nil, err
		}
		bound, err = a.bindActionSubject(bound, a.GetKey()+"/record")
		if err != nil {
			return nil, err
		}
		if allowed, err := resourceAllowed(a.authorizer()(bound)); err != nil {
			return nil, err
		} else if !allowed {
			return nil, auth.DenyAsNotFound()
		}

		return bound.subjectInstance(), nil
	}

	return &subject
}

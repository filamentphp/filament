package filament

import (
	"fmt"
	"reflect"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/db"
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

// GetEditFormContentComponent builds the registered edit form for a custom edit page layout.
func (r *Resource[T]) GetEditFormContentComponent() (*Form, error) {
	return r.editFormContentComponent(nil)
}

// A page's fields replace the action's, so saving writes only those.
func (r *Resource[T]) editFormContentComponent(fields *Schema) (*Form, error) {
	action, err := r.editPageAction()
	if err != nil {
		return nil, err
	}
	action, _ = action.saveFill()
	schema := action.getActionSchema()
	if fields != nil {
		schema = new(fixed(fields))
	}
	subject := NewSubject[T]().ResolveUsing(func(ctx *Context) (*T, error) {
		page := memoOf(ctx).page
		if page == nil || page.resource != r || !page.editRecord {
			return nil, auth.DenyAsNotFound()
		}

		return page.recordContext(ctx).Subject[T]()
	})
	form := action.saveForm(action.GetKey(), nil, schema).Subject(subject).
		SubmitActionLabel(translated("filament-panels::resources/pages/edit-record.form.actions.save.label")).
		SubmitAction(func(button *Action) *Action { return button.KeyBindings("mod+s") })
	form.refreshPage = r.refreshEditPage
	cancel := NewAction("cancel").Label(translated("filament-panels::resources/pages/edit-record.form.actions.cancel.label")).Color(ColorGray).
		Visible(canAccessIndex).URL(func(ctx *Context) (string, error) { return r.URL().Build(ctx) })

	return form.Footer(Start(NewSchema(cancel))), nil
}

func canAccessIndex(ctx *Context) (bool, error) {
	memo := memoOf(ctx)
	index := memo.page.resourceIndex
	if index == nil {
		return false, nil
	}
	_, accessible, err := bindPage(ctx, memo.panel, memo.panel.pageRouteName(index), "", "", true)

	return accessible != nil, err
}

func (r *Resource[T]) accessibleEditRecord(ctx *Context, name string) (*T, string, error) {
	record, err := ctx.Subject[T]()
	if err != nil || record == nil {
		return nil, "", err
	}
	// An After hook can change a custom route key without updating the saved instance.
	if r.routeKeyAttribute(record) != "" {
		primary, err := r.actionSubjectKey(ctx)
		if err != nil {
			return nil, "", err
		}
		saved, err := r.findModel(ctx, primary, false)
		if db.IsNotFound(err) {
			return nil, "", nil
		}
		if err != nil {
			return nil, "", err
		}
		record = &saved
	}
	key, err := resourceRouteKey(record, "")
	if err != nil {
		return nil, "", nil
	}
	memo := memoOf(ctx)
	var query string
	if memo.page.editRecord && memo.page.name == name && memo.request.PathValue("record") == key {
		query = memo.request.URL.RawQuery
	}
	bound, page, err := bindPage(ctx, memo.panel, resourceRouteName(memo.panel.id, r.slug, name), key, query, true)
	if err != nil || page == nil {
		return nil, "", err
	}
	// A custom route key may also name another record.
	resolved, err := page.recordContext(bound).Subject[T]()
	if err != nil || resolved == nil || persistenceKey(resolved) != persistenceKey(record) {
		return nil, "", err
	}

	return resolved, key, nil
}

func (r *Resource[T]) refreshEditPage(ctx *Context, response *methodResponse) error {
	name := memoOf(ctx).page.name
	fresh, key, err := r.accessibleEditRecord(ctx, name)
	if err != nil {
		return err
	}
	if fresh != nil && key == ctx.Request().PathValue("record") {
		ctx.subject.instance = fresh

		return nil
	}
	// Redirecting a section save would discard the rest of the draft.
	if response.SavedPaths != nil {
		*response = methodResponse{SavedWithoutReload: true}

		return nil
	}
	target := r.URL()
	if fresh != nil {
		target.Page(name).Record(fresh)
	} else if allowed, err := canAccessIndex(ctx); err != nil {
		return err
	} else if !allowed {
		*response = methodResponse{SavedWithoutReload: true}

		return nil
	}
	response.ActionSuccess.RedirectURL, err = target.Build(ctx)

	return err
}

func (r *Resource[T]) editPageAction() (*Action, error) {
	action, err := LookupAction(r, "edit")
	if err != nil || action.resourceAction == nil || action.resourceAction.ability != abilityEdit {
		return nil, fmt.Errorf("filament: register actions.NewEditAction() on resource %q to use its edit page", r.slug)
	}

	return action, nil
}

func (r *Resource[T]) bindEdit(template *Action) registeredAction {
	if template.approval != nil {
		panic("filament: edit actions cannot use RequiresApproval")
	}

	template.resourceAction.heading = NewProp[string](func(ctx *Context) (string, error) {
		label, err := r.recordTitle(ctx)
		if err != nil {
			return "", err
		}

		return localization.Get(ctx, "filament-actions::edit.single.modal.heading", "label", label), nil
	})

	return r.bindSave(template)
}

func (r *Resource[T]) recordTitle(ctx *Context) (string, error) {
	label := r.titleCaseSingularLabel()
	record, _ := ctx.subjectInstance().(*T)
	if record == nil || r.titleAttribute == "" {
		return label, nil
	}
	if r.source != nil {
		row, err := r.projectSourceRecord(ctx, any(record).(*Record), []string{r.titleAttribute})
		if err != nil {
			return "", err
		}
		if value := row.Attributes[r.titleAttribute]; value != nil && strings.TrimSpace(fmt.Sprint(value)) != "" {
			label = fmt.Sprint(value)
		}

		return label, nil
	}
	if allowed, err := r.canReadFormAttribute(ctx, r.titleAttribute); err != nil || !allowed {
		return label, err
	}
	field, err := persistenceColumn[T](r.titleAttribute)
	if err != nil {
		return "", err
	}
	value := reflect.Indirect(field.Value(reflect.ValueOf(record).Elem()))
	if value.IsValid() && strings.TrimSpace(fmt.Sprint(value.Interface())) != "" {
		label = fmt.Sprint(value.Interface())
	}

	return label, nil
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
	refresh := a.resourceAction != nil && (a.resourceAction.ability == abilityEdit || a.resourceAction.ability == abilityRelationship || a.isView() || a.resourceAction.source != nil && a.requiresRecordLock)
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

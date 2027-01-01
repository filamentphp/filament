package filament

import (
	"errors"

	"go.laravel.com/auth"
)

type viewRecord struct {
	beforeFill, afterFill func(*Context) error
	mutate                func(*Context, map[string]any) (map[string]any, error)
	bind                  func(*Context) error
	useForm               bool
	form                  func(*Context) *Schema
}

// NewViewRecord displays the route record using the resource's infolist or disabled form.
func NewViewRecord(path string) *Page {
	page := NewRecordPage(path)
	page.viewRecord = &viewRecord{}

	return page
}

// BeforeFill runs before loading the disabled form, not when displaying entries.
func (p *Page) BeforeFill(hook func(*Context) error) *Page {
	p.viewSettings().beforeFill = hook

	return p
}

// MutateFormDataBeforeFill changes the readable data used to fill the disabled form.
func (p *Page) MutateFormDataBeforeFill(mutate func(*Context, map[string]any) (map[string]any, error)) *Page {
	p.viewSettings().mutate = mutate

	return p
}

// AfterFill runs with the disabled form's initial state.
func (p *Page) AfterFill(hook func(*Context) error) *Page {
	p.viewSettings().afterFill = hook

	return p
}

func (p *Page) viewSettings() *viewRecord {
	if p.viewRecord == nil {
		panic("filament: view form hooks require a NewViewRecord page")
	}

	return p.viewRecord
}

func (r *Resource[T]) configureViewPage(page *Page) {
	page.titleKey = "filament-panels::resources/pages/view-record.title"
	page.titleReplacements = []any{"label", r.titleCaseSingularLabel()}
	view := new(*page.viewRecord)
	page.viewRecord = view
	view.bind = r.bindViewRecord
	schema := page.content.snapshot()
	if page.content == nil {
		schema = r.GetInfolist()
		if len(schema.children()) == 0 {
			schema = r.GetForm()
			view.useForm = true
		}
	}
	schema.subject = subjectSetting{}
	view.useForm = view.useForm || schema.hasViewFields()
	page.content = schema
	if view.useForm {
		page.content = viewFormSchema(schema, nil)
	}
	records := r.recordsForActions()
	view.form = func(ctx *Context) *Schema {
		// Keep header entries independent of the form's transformed values.
		form := newViewForm(schema).Subject(records.viewSubject(ctx.subjectInstance().(*T)))
		form.beforeFill, form.afterFill = view.beforeFill, view.afterFill
		if view.mutate != nil {
			form.prepareView = func(ctx *Context) error {
				return records.mutateViewData(ctx, ctx.subject.view, view.mutate, false)
			}
		}

		return NewSchema(form)
	}

	if page.headerActions == nil && r.pages["edit"] != nil {
		page.HeaderActions(NewAction("edit").Label(translated("filament-actions::edit.single.label")).linkToResourcePage(r, "edit"))
	}
}

func (r *Resource[T]) bindViewRecord(ctx *Context) error {
	record := ctx.subjectInstance().(*T)
	if allowed, err := r.CanView(ctx, record); err != nil {
		return err
	} else if !allowed {
		return auth.DenyAsNotFound()
	}
	ctx.subject.view = r.recordsForActions().viewSubject(record).view

	return nil
}

func (r *Resource[T]) recordPageKey(ctx *Context, name string) (string, error) {
	record := ctx.subjectInstance().(*T)
	// A route key can be an attribute that the table doesn't display, or that
	// a visitor already supplied in the URL. Neither grants access to it.
	if attribute := r.routeKeyAttribute(record); attribute != "" {
		if allowed, err := r.recordsForActions().canReadFormAttribute(ctx, attribute); err != nil || !allowed {
			return "", err
		}
	}
	key, err := resourceRouteKey(record, "")
	if errors.Is(err, errInvalidResourceRouteKey) {
		return "", nil
	}
	if err != nil {
		return "", err
	}
	// Outside its parent's pages, a nested record has no parent to open under.
	if r.parent != nil && !hasCurrentParent(ctx, r) {
		return "", nil
	}
	parents, err := parentRouteKeys(ctx, r)
	if err != nil {
		return "", err
	}
	panel := memoOf(ctx).panel
	if allowed, err := r.canOpenRecordPage(ctx, panel, record, resourceRouteName(panel.id, r.slug, name), key, parents, ""); err != nil || !allowed {
		return "", err
	}

	return key, nil
}

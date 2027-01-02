package filament

import (
	"context"
	"errors"
	"maps"
	"slices"
	"strings"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

type saveSettings struct {
	schema                                               func() *Schema
	mutate                                               func(*Context, map[string]any) (map[string]any, error)
	beforeFill, afterFill, beforeValidate, afterValidate func(*Context) error
	persistence                                          func(*formSettings, map[string]any) *persistentForm
}

type actionSuccess struct {
	RedirectURL string         `json:"redirectUrl,omitempty"`
	Preserve    map[string]any `json:"preserve,omitzero"`
}

// Form sets the default schema for the resource's record forms.
func (r *Resource[T]) Form[V fixedSchemaContent](schema V) *Resource[T] {
	r.form = fixedSchema(schema)
	return r
}

// GetForm returns a copy of the resource's form schema.
func (r *Resource[T]) GetForm() *Schema { return r.form.snapshot() }

// MutateDataUsing changes validated values before a create or edit action writes them.
func (a *Action) MutateDataUsing(mutate func(*Context, map[string]any) (map[string]any, error)) *Action {
	a.saveSettings().mutate = mutate
	return a
}

// BeforeFormFilled runs before the form loads its initial values.
func (a *Action) BeforeFormFilled(hook func(*Context) error) *Action {
	a.saveSettings().beforeFill = hook
	return a
}

// AfterFormFilled runs with the initial draft.
func (a *Action) AfterFormFilled(hook func(*Context) error) *Action {
	a.saveSettings().afterFill = hook
	return a
}

// BeforeFormValidated runs before validation of the submitted draft.
func (a *Action) BeforeFormValidated(hook func(*Context) error) *Action {
	a.saveSettings().beforeValidate = hook
	return a
}

// AfterFormValidated runs after successful validation and before mutation.
func (a *Action) AfterFormValidated(hook func(*Context) error) *Action {
	a.saveSettings().afterValidate = hook
	return a
}

// GetForm builds an inline form from a create or edit action.
func (a *Action) GetForm() *Form {
	if a.isRegistered == nil && a.save != nil {
		bound, err := a.bindLocal(a.resourceAction.model, nil)
		if err != nil {
			panic(err)
		}
		a = bound.placement()
	}
	if a.create == nil {
		button, _ := a.saveFill()

		return button.saveForm(a.GetKey(), nil, button.getActionSchema()).SubmitActionLabel(translated("filament-actions::edit.single.modal.actions.save.label"))
	}
	if a.retryable {
		panic("filament: retryable create actions require a modal, slide-over or create page")
	}

	return a.inlineForm(nil).SubmitActionLabel(translated("filament-actions::create.single.modal.actions.create.label"))
}

// RunCreate validates the same form without a page and returns the saved
// record. Call it on the definition or a placement from [LookupAction].
func (a *Action) RunCreate[T any](ctx context.Context, resource *Resource[T], data map[string]any) (*T, error) {
	return a.runSave(ctx, resource, abilityCreate, nil, data, nil)
}

// RunEdit validates the same form and updates a scoped record without a page.
func (a *Action) RunEdit[T any](ctx context.Context, resource *Resource[T], key any, data map[string]any) (*T, error) {
	return a.runSave(ctx, resource, abilityEdit, key, data, nil)
}

// RunEditWithReadIdentifier also checks that the record matches a previous read.
func (a *Action) RunEditWithReadIdentifier[T any](ctx context.Context, resource *Resource[T], key any, data map[string]any, identifier string) (*T, error) {
	return a.runSave(ctx, resource, abilityEdit, key, data, &identifier)
}

func (a *Action) runSave[T any](ctx context.Context, resource *Resource[T], ability resourceAbility, key any, data map[string]any, identifier *string) (*T, error) {
	template := resource.action(a.GetKey()).template
	if !a.matchesResourceAction(template) || template.resourceAction.ability != ability {
		return nil, errors.New("filament: expected a registered record form action")
	}
	if template.parentRelationship() != nil && template.approval != nil {
		return nil, errApprovalRequired(ctx)
	}
	ctx = a.runContext(ctx, template)
	button := a
	if a.runSource() == template.resourceAction.definition {
		var err error
		if button, err = LookupAction(resource, a.GetKey()); err != nil {
			return nil, err
		}
	}

	return button.submitRecord[T](ctx, key, data, identifier)
}

func (a *Action) submitRecord[T any](ctx context.Context, key any, data map[string]any, identifier *string) (*T, error) {
	button, _ := a.saveFill()
	submit := func(here *Context) (*T, error) {
		form := button.saveForm("form", here, button.getActionSchema()).SubmitDirectly(true)
		var record *T
		form.savedRecord = func(saved any) { record = saved.(*T) }
		if err := form.submitOnce(here, "form", data); err != nil {
			return nil, err
		}

		return record, nil
	}
	if button.create != nil {
		here := newContext(withActionMemo(ctx), nil)
		if err := button.authorizer()(here); err != nil {
			return nil, err
		}

		return submit(here)
	}

	return button.resourceAction.run(ctx, func(transaction context.Context) (*T, error) {
		here := newContext(withActionMemo(transaction), nil)
		if err := button.resourceAction.prepare(here, key, identifier); err != nil {
			return nil, err
		}
		if button.authorize != nil {
			if err := button.authorize(here); err != nil {
				return nil, err
			}
		}

		return submit(here)
	})
}

// A caller may already have a form with the same key in this request.
func withActionMemo(ctx context.Context) context.Context {
	previous := memoOf(ctx)
	ctx = withMemo(ctx)
	if previous != nil {
		memo := memoOf(ctx)
		memo.request, memo.panel, memo.page = previous.request, previous.panel, previous.page
	}

	return ctx
}

func (a *Action) saveSettings() *saveSettings {
	if a.save == nil {
		panic("filament: this setting requires a create or edit action")
	}
	// A placement shares its original settings until it customizes them.
	a.save = new(*a.save)

	return a.save
}

func (r *modelRecords[T]) bindSave(template *Action) registeredAction {
	action := template.resourceAction
	action.defaults = func(_ *Context, props map[string]any) error {
		// Resolve these only after the record has been saved.
		delete(props, "successNotification")
		delete(props, "successNotificationTitle")
		delete(props, "successRedirectUrl")

		return nil
	}
	using, ok := action.using.(func(*Context, *T) error)
	if !ok && action.using != nil {
		panic("filament: Using must match the resource's model type")
	}
	if action.parent != nil && using != nil {
		custom := using
		using = func(ctx *Context, record *T) error {
			parent, err := action.parent.resolve(ctx, true)
			if err != nil {
				return err
			}
			action.parent.bindScope(ctx, parent)
			if template.create == nil && template.replicate == nil {
				return custom(ctx, record)
			}
			// A callback returning an existing model must never turn create into attach.
			created := map[string]bool{}
			here := *ctx
			here.Context = context.WithValue(ctx.Context, relatedInserts{}, func(event any) {
				if insert, ok := event.(model.Created[T]); ok {
					created[persistenceKey(&insert.Model)] = true
				}
			})
			if err := custom(&here, record); err != nil {
				return err
			}
			if !created[persistenceKey(record)] {
				return ErrActionFailed
			}

			return nil
		}
	}
	settings := template.saveSettings()
	settings.schema = func() *Schema {
		// A replicate action has no default form.
		if r.host == nil || template.replicate != nil {
			return NewSchema()
		}

		return r.host.GetForm()
	}
	settings.persistence = func(form *formSettings, extra map[string]any) *persistentForm {
		mapping := NewModelPersistence[T]().AuthorizeUsing(func(ctx *Context, operation PersistenceOperation) error {
			if template.replicate != nil {
				return r.authorizeReplicaWrite(ctx, operation, action)
			}
			if (operation == PersistenceOperationCreate) != (template.create != nil) {
				return auth.Allow(false)
			}
			if operation == PersistenceOperationUpdate {
				// The locked record can differ from the one that opened the form.
				// API writes have no form, so they check the registered action.
				if form == nil {
					return template.authorizer()(ctx)
				}

				return form.saveAction.authorizer()(ctx)
			}

			return action.authorize(ctx)
		})
		for column, value := range extra {
			mapping.Value(column, value)
		}
		if parent := action.parent; parent != nil {
			if !parent.read.linked {
				mapping.Value(parent.read.remote.Column, func(ctx *Context) (any, error) {
					owner, err := parent.resolve(ctx, true)
					if err != nil {
						return nil, err
					}

					return parent.local(owner), nil
				})
			}
			mapping.GenerationUsing(func(ctx *Context, _ *T) (string, error) { return parent.identity(ctx) })
		}
		if template.replicate != nil {
			r.replicateWith(mapping, template, form, using)
		} else if template.create == nil {
			mapping.editResource = r
			mapping.update = using
			if form != nil {
				mapping.schema = form.schema.children()
				button := form.saveAction
				if button.fill == nil && button.fillUsing == nil {
					mapping.mutateFill = button.mutateRecordDataUsing
					if len(action.pivotAttributes) != 0 {
						mutate := mapping.mutateFill
						mapping.mutateFill = func(ctx *Context, data map[string]any) (map[string]any, error) {
							data, err := action.fillPivot(ctx, data)
							if err != nil || mutate == nil {
								return data, err
							}

							return mutate(ctx, data)
						}
					}
				}
			}
		} else if using != nil {
			mapping.CreateUsing(func(ctx *Context, record *T, _ db.Values) error {
				if err := using(ctx, record); err != nil {
					return err
				}
				_, err := r.actionSubjectKey(recordContext(ctx, record))
				if err != nil && ctx.actionFeedback != nil && ctx.actionFeedback.outcome == "failure" {
					return resourceActionFailure{cause: err}
				}

				return err
			})
		}

		return mapping.form()
	}

	return r.bindResourceAction(template, func(ctx context.Context, record *T) error {
		if r.host == nil {
			return nil
		}
		if template.create != nil {
			return r.host.AuthorizeCreate(ctx)
		}
		if err := r.host.AuthorizeView(ctx, record); err != nil {
			return err
		}
		if template.replicate != nil {
			if err := r.host.AuthorizeCreate(ctx); err != nil {
				return err
			}

			return r.host.AuthorizeReplicate(ctx, record)
		}

		return r.host.AuthorizeEdit(ctx, record)
	}, Method{writes: true, call: func(*Context, map[string]any) (any, error) {
		return nil, errors.New("filament: saving a record requires a validated form")
	}})
}

type relatedInserts struct{}

func observeRelatedInsert(ctx context.Context, event any) error {
	if observe, ok := ctx.Value(relatedInserts{}).(func(any)); ok {
		observe(event)
	}

	return nil
}

func (a *ActionBase[Self]) saveModal(modal *modalSettings) error {
	if modal.schema.dynamic() {
		return errors.New("filament: a record form needs a fixed schema; put dynamic fields inside a section")
	}
	button, bindings := any(a.self).(*Action).saveFill()
	modal.saveAction = button
	modal.fill = nil
	if len(bindings) != 0 {
		modal.fill = map[string]map[string]any{"form": bindings}
	}
	if a.create == nil {
		// Recheck the record and its permissions every time the editor opens.
		modal.lazy = new(true)
		modal.defaultSubmitActionLabel = "filament-actions::edit.single.modal.actions.save.label"
		if a.resourceAction.ability == abilityReplicate {
			replicateModal(modal, a.requiresConfirmation)
			modal.primarySubmitForGrayTrigger(a.color)
		}

		return nil
	}
	modal.defaultSubmitActionLabel = "filament-actions::create.single.modal.actions.create.label"
	if another := button.GetCreateAnotherAction(); another != nil {
		modal.extraFooterActions = append(slices.Clip(modal.extraFooterActions), another)
	}

	return nil
}

// Fixed overrides belong to the initial draft and its baseline. Only a modal
// can bind expressions that read the opening owner's state in the browser.
func (a *Action) saveFill() (*Action, map[string]any) {
	if a.fill == nil {
		return a, nil
	}
	button := *a
	button.fill = map[string]any{}
	bindings := map[string]any{}
	for path, value := range a.fill {
		if expression, ok := value.(interface{ binding() *expressionNode }); ok {
			node := expression.binding()
			if node == nil || node.op != "value" {
				bindings[path] = value
				continue
			}
			value = node.value
		}
		if a.create != nil {
			// A dotted default targets a field, not a replacement collection.
			button.fill[path] = cloneStateValue(value)
		} else {
			button.fill = setIn(button.fill, strings.Split(path, "."), cloneStateValue(value)).(map[string]any)
		}
	}

	return &button, bindings
}

func (a *Action) saveForm(key string, owner *Context, schema *Prop[*Schema]) *Form {
	if a.save == nil || a.isRegistered == nil || schema == nil || schema.dynamic() {
		panic("filament: use actions.Lookup for a create or edit action with a fixed schema")
	}
	form := NewForm(key).Schema(schema.value).WithoutSuccessNotification()
	form.saveAction = a
	form.beforeFill, form.afterFill = a.save.beforeFill, a.save.afterFill
	if a.resourceAction.source == nil {
		form.persistence = a.save.persistence(&form.formSettings, nil)
	}
	if a.replicate != nil {
		// The copy is new, so there is no saved version to protect.
		return form.Subject(a.editSubject(owner))
	}
	if a.create == nil {
		return form.Subject(a.editSubject(owner)).ProtectAgainstConflicts(a.resourceAction.source == nil)
	}

	return form.Visible(func(ctx *Context) (bool, error) {
		return resourceAllowed(a.authorizer()(ctx))
	})
}

func (f *formSettings) checkSaveArguments(ctx *Context, request *methodRequest) error {
	ctx.mount = maps.Clone(ctx.mount)
	if ctx.mount == nil {
		ctx.mount = map[string]any{}
	}
	maps.Copy(ctx.mount, request.Arguments)
	if f.saveAction.create != nil && request.Arguments["another"] == true {
		allowed, err := f.saveAction.create.another.Resolve(ctx)
		if err != nil {
			return err
		}
		if !allowed {
			return errForbiddenSurface(ctx)
		}
	}

	return nil
}

// Both the form and the API supply validated state. Only a form has a schema
// to map fields and relationships; API state already uses attribute names.
func (a *Action) prepareSave(ctx *Context, form *formSettings, declared []Component, saved func(*Context)) {
	settings := a.save
	// Pivot values belong to the link to the parent, not to the related record.
	var pivotInput any
	var pivotSupplied bool
	if a.resourceAction.parent != nil {
		data := ctx.State.All()
		if pivotInput, pivotSupplied = data[pivotState]; pivotSupplied {
			delete(data, pivotState)
			ctx.State = NewFormState(data)
		}
	}
	reconciled := copyState(ctx.State)
	before := a.before
	a.before = func(ctx *Context) error {
		if form != nil && settings.afterValidate != nil {
			if err := settings.afterValidate(ctx); err != nil {
				return err
			}
		}
		if form != nil && a.resourceAction.source != nil {
			data, err := a.resourceAction.source.sourceFormData(ctx)
			if err != nil {
				return err
			}
			ctx.State = NewFormState(data)
		}
		if settings.mutate != nil {
			data, err := settings.mutate(ctx, ctx.State.All())
			if err != nil {
				return err
			}
			ctx.State = NewFormState(data)
		}
		if before != nil {
			return before(ctx)
		}

		return nil
	}
	a.transaction = a.resourceAction.source == nil
	a.handler.call = func(writing *Context, _ map[string]any) (any, error) {
		if a.resourceAction.source != nil {
			if err := a.resourceAction.saveSource(writing); err != nil {
				return nil, err
			}
			saved(writing)

			return nil, nil
		}
		if edit := editing(writing); edit != nil {
			if err := edit.checkMutation("", reconciled, writing.State.values()); err != nil {
				return nil, err
			}
		}
		var pivot db.Values
		if a.resourceAction.parent != nil || len(a.resourceAction.pivotAttributes) != 0 {
			var err error
			if pivot, err = a.pivotData(writing, pivotInput, pivotSupplied); err != nil {
				return nil, err
			}
		}
		var mapping *persistentForm
		switch {
		case form == nil:
			mapping = settings.persistence(nil, writing.State.All())
		case settings.mutate != nil:
			extra := writing.State.All()
			for path := range reconciled.values() {
				delete(extra, path)
			}
			mapping = settings.persistence(form, extra)
		default:
			mapping = form.persistence
		}
		if err := mapping.save(writing, declared, false); err != nil {
			return nil, err
		}
		// Keep the saved instance local to the action, not the next draft.
		instance := *writing.subject
		instance.instance = writing.subjectInstance()
		owner := instance.parent
		writing.subject = &instance
		saved(writing)

		if parent := a.resourceAction.parent; parent != nil {
			key := parent.childKey(instance.instance)
			switch {
			case (a.create != nil || a.replicate != nil) && parent.read.linked && len(a.resourceAction.pivotAttributes) != 0:
				// Insert the link with its values, or update the link a custom write made.
				if err := parent.savePivot(writing, owner.instance, instance.instance, pivot, true); err != nil {
					return nil, err
				}
			case (a.create != nil || a.replicate != nil) && parent.read.linked:
				if err := parent.attach(writing, owner.instance, key); err != nil {
					return nil, err
				}
			case len(pivot) != 0:
				if err := parent.savePivot(writing, owner.instance, instance.instance, pivot, false); err != nil {
					return nil, err
				}
			}

			return checkRelationshipOwnership(func() error {
				owner, err := parent.resolve(writing, true)
				if err != nil {
					return err
				}

				return parent.member(writing, parent.local(owner), key, true)
			}), nil
		}

		return nil, nil
	}
}

func (f *formSettings) submitSave(ctx *Context, source *FormState, declared []Component, request *methodRequest, response *methodResponse, attempt *actionAttempt) error {
	action := *f.saveAction
	if attempt == nil {
		if err := f.checkSaveArguments(ctx, request); err != nil {
			return err
		}
	}
	another := action.create != nil && request.Arguments["another"] == true
	if action.resourceAction.parent != nil {
		// A hidden or disabled field drops its value, so remember what was sent.
		// A direct run may also supply pivot values without a field, as
		// attaching does.
		input := &pivotInput{paths: requestPaths(request.State), direct: response == nil}
		if input.direct {
			input.values, input.supplied = pivotValues(request.State)
			// Never restore a value that a field's submission rules excluded.
			if values, ok := input.values.(map[string]any); ok {
				unfielded := map[string]any{}
				for name, value := range values {
					if ctx.where.tree == nil || len(ctx.where.tree.fieldsAt(relatedPivotPath(name))) == 0 {
						unfielded[name] = value
					}
				}
				input.values, input.supplied = unfielded, len(unfielded) != 0
			}
		}
		withPivotInput(ctx, input)
	}
	var saved *Context
	action.prepareSave(ctx, f, declared, func(writing *Context) { saved = writing })
	if response == nil {
		ctx.actionFeedback = &actionOutcome{}
		var err error
		if action.create != nil {
			_, err = action.resourceAction.run(ctx, func(transaction context.Context) (any, error) {
				here := *ctx
				here.Context = transaction
				if err := action.resourceAction.prepare(&here, nil, nil); err != nil {
					return nil, err
				}

				return action.process(&here, action.handler, nil)
			})
		} else {
			// RunEdit already locked the record before validating its form.
			_, err = action.process(ctx, action.handler, nil)
		}
		if err == nil && f.savedRecord != nil {
			f.savedRecord(saved.subjectInstance())
		}

		return err
	}
	var result any
	var err error
	if attempt == nil {
		result, err = action.execute(ctx, nil)
	} else {
		result, err = action.executePrepared(ctx, nil, attempt, nil)
	}
	if err != nil {
		return err
	}
	response.setResult(result, request.Method)
	if response.Outcome != "" {
		return nil
	}
	feedback := func(bound *Context) error {
		// A scoped save uses the triggering action's feedback, not the editor's.
		if request.Method == "action" {
			return nil
		}

		return action.successEffects(bound, saved, source, another, response)
	}
	if edit := editing(ctx); edit != nil {
		// Only the outer comparison transaction can confirm an edit.
		edit.afterSave = func(bound *Context) error {
			bound.subject.instance = saved.subjectInstance()
			bound.subject.revision++

			return feedback(bound)
		}

		return nil
	}
	request.saved = true

	return feedback(ctx)
}

func (a *Action) successEffects(ctx, saved *Context, source *FormState, another bool, response *methodResponse) error {
	// Copy the context, since the transaction's rows may still read the old one.
	after := *saved
	after.Context = ctx.Context
	saved = &after
	success := &actionSuccess{}
	response.ActionSuccess = success
	notification, err := savedNotification(saved, a.options)
	if err != nil {
		return err
	}
	if another {
		settings := a.create
		values := source.All()
		if settings.preserve != nil {
			if values, err = settings.preserve(saved, values); err != nil {
				return err
			}
		}
		if settings.preserve != nil || settings.retain != nil {
			success.Preserve, err = ctx.where.tree.preservedValues(ctx, source, values, settings.retain)
		}
	} else {
		redirect, _ := a.options["successRedirectUrl"].(Prop[string])
		success.RedirectURL, err = redirect.Resolve(saved)
	}
	if err != nil || notification == nil {
		return err
	}

	return notification.Send(ctx.Request())
}

func savedNotification(saved *Context, options actionOptions) (*Notification, error) {
	var message popup
	if setting, ok := options["successNotification"].(Prop[popup]); ok {
		var err error
		if message, err = setting.Resolve(saved); err != nil {
			return nil, err
		}
	} else if setting, ok := options["successNotificationTitle"].(Prop[string]); ok {
		title, err := setting.Resolve(saved)
		if err != nil || title == "" {
			return nil, err
		}
		message.Title = title
	} else {
		return nil, nil
	}
	if message.Status == "" {
		message.Status = "success"
	}

	return &Notification{message: message}, nil
}

// Project preserved values onto browser paths, including repeater children but
// not hidden values or passwords that may also be in the original draft. A
// listed field keeps its own value, and a listed repeater keeps its rows.
func (t *tree) preservedValues(ctx *Context, source *FormState, values map[string]any, listed []string) (map[string]any, error) {
	shown, err := t.browserPaths(ctx, source)
	if err != nil {
		return nil, err
	}
	preserved := map[string]any{}
	for path := range shown.fields {
		if listed != nil && !slices.ContainsFunc(listed, func(root string) bool {
			return path == root || strings.HasPrefix(path, root+".")
		}) {
			continue
		}
		value, present := values[path]
		if !present {
			value, present = getPath(values, path)
		}
		if !present {
			continue
		}
		for _, index := range t.fieldsAt(path) {
			entry := &t.entries[index]
			hidden, _, _, err := t.hiddenDisabled(ctx, index, source)
			if err != nil {
				return nil, err
			}
			if hidden {
				delete(preserved, path)
				break
			}
			if field, ok := entry.component.(interface{ CanPreserveValue(*Context) (bool, error) }); ok {
				visible, err := field.CanPreserveValue(t.contextFor(ctx, index, source))
				if err != nil {
					return nil, err
				}
				if !visible {
					delete(preserved, path)
					break
				}
			}
			preserved[path] = entry.field.flat(value)
		}
	}

	return preserved, nil
}

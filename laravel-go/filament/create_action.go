package filament

import (
	"context"
	"errors"
	"maps"
	"slices"
	"strings"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/str"
)

type createSettings struct {
	inherit                                              func(*Action)
	another                                              Prop[bool]
	configureAnother                                     func(*Action) *Action
	retain                                               []string
	preserve                                             func(*Context, map[string]any) (map[string]any, error)
	mutate                                               func(*Context, map[string]any) (map[string]any, error)
	beforeFill, afterFill, beforeValidate, afterValidate func(*Context) error
	persistence                                          func(map[string]any) *persistentForm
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

// AuthorizeCreateUsing sets the create policy independently of resource access.
func (r *Resource[T]) AuthorizeCreateUsing(authorize func(context.Context) error) *Resource[T] {
	if authorize == nil {
		panic("filament: AuthorizeCreateUsing takes a callback, not nil")
	}
	r.authorizeCreate = authorize

	return r
}

// AuthorizeCreate returns the policy's denial or error, allowing creation by default.
func (r *Resource[T]) AuthorizeCreate(ctx context.Context) error {
	if r.authorizeCreate == nil {
		return nil
	}

	return r.authorizeCreate(ctx)
}

// CanCreate reports denials as false and preserves policy errors.
func (r *Resource[T]) CanCreate(ctx context.Context) (bool, error) {
	return resourceAllowed(r.AuthorizeCreate(ctx))
}

// NewCreateAction opens the resource's form to create a record.
func NewCreateAction() *Action {
	action := NewAction("create").SuccessNotificationTitle("Created").Icon(func(ctx *Context) (string, error) {
		if ctx.where.inMenu {
			return HeroiconPlus, nil
		}

		return "", nil
	})
	action.label = nil
	action.create = &createSettings{another: fixed(true)}
	action.resourceAction = &resourceAction{
		failure: "The record could not be created.",
		builtIn: "actions.NewCreateAction",
		ability: abilityCreate,
		bind: func(source ActionSource, template *Action) registeredAction {
			resource, ok := source.(interface {
				bindCreate(*Action) registeredAction
			})
			if !ok {
				panic("filament: register a create action on a resource")
			}

			return resource.bindCreate(template)
		},
	}

	return action
}

// MutateDataUsing changes validated values before the create action writes them.
func (a *Action) MutateDataUsing(mutate func(*Context, map[string]any) (map[string]any, error)) *Action {
	a.createSettings().mutate = mutate
	return a
}

// BeforeFormFilled runs before the form loads its initial values.
func (a *Action) BeforeFormFilled(hook func(*Context) error) *Action {
	a.createSettings().beforeFill = hook
	return a
}

// AfterFormFilled runs with the initial draft.
func (a *Action) AfterFormFilled(hook func(*Context) error) *Action {
	a.createSettings().afterFill = hook
	return a
}

// BeforeFormValidated runs before validation of the submitted draft.
func (a *Action) BeforeFormValidated(hook func(*Context) error) *Action {
	a.createSettings().beforeValidate = hook
	return a
}

// AfterFormValidated runs after successful validation and before mutation.
func (a *Action) AfterFormValidated(hook func(*Context) error) *Action {
	a.createSettings().afterValidate = hook
	return a
}

// CreateAnother controls whether users can start a new draft after saving.
func (a *Action) CreateAnother[V bool | func(*Context) (bool, error) | Expression[bool]](condition V) *Action {
	a.createSettings().another = NewProp[bool](condition)
	return a
}

// CreateAnotherAction customizes the additional submit button.
func (a *Action) CreateAnotherAction(configure func(*Action) *Action) *Action {
	a.createSettings().configureAnother = configure
	return a
}

// PreserveFormDataWhenCreatingAnother selects field paths or values for the next draft.
func (a *Action) PreserveFormDataWhenCreatingAnother[V []string | func(*Context, map[string]any) (map[string]any, error)](preserve V) *Action {
	settings := a.createSettings()
	fields, _ := any(preserve).([]string)
	settings.retain = slices.Clone(fields)
	settings.preserve, _ = any(preserve).(func(*Context, map[string]any) (map[string]any, error))

	return a
}

// GetCreateAnotherAction builds the additional submit button unless disabled.
func (a *Action) GetCreateAnotherAction() *Action {
	settings := a.create
	if enabled, fixed := settings.another.Value(); fixed && !enabled {
		return nil
	}
	button := NewAction("createAnother").Label("Create & create another").Color(ColorGray).Submit().
		Arguments(map[string]any{"another": true}).ResetFormAfterSubmit()
	switch {
	case settings.another.using != nil:
		button.Visible(settings.another.using)
	case settings.another.expr != nil:
		button.Visible(Expression[bool]{node: settings.another.expr})
	}

	return configureFooterAction(button, settings.configureAnother)
}

// GetForm builds a standalone form from a registered create action placement.
func (a *Action) GetForm() *Form {
	form := a.createForm(a.GetKey()).SubmitActionLabel("Create")
	if another := a.GetCreateAnotherAction(); another != nil {
		form.Footer(Start([]Component{another}))
	}

	return form
}

// RunCreate validates the same form without a page and returns the saved
// record. Call it on the definition or a placement from [LookupAction].
func (a *Action) RunCreate[T any](ctx context.Context, resource *Resource[T], data map[string]any) (*T, error) {
	template := resource.action(a.GetKey()).template
	if template == nil || template.create == nil || a.resourceAction == nil ||
		(a != template.resourceAction.definition && a.resourceAction.definition != template.resourceAction.definition) {
		return nil, errors.New("filament: expected a registered create action")
	}
	button := a
	if a == template.resourceAction.definition {
		var err error
		if button, err = LookupAction(resource, a.GetKey()); err != nil {
			return nil, err
		}
	}
	here := newContext(withMemo(ctx), nil)
	if err := button.authorizer()(here); err != nil {
		return nil, err
	}
	form := button.createForm("form").SubmitDirectly(true)
	var record *T
	form.createRecord = func(saved any) { record = saved.(*T) }
	if err := form.submitOnce(here, "form", data); err != nil {
		return nil, err
	}

	return record, nil
}

func (a *Action) createSettings() *createSettings {
	if a.create == nil {
		panic("filament: this setting requires a create action")
	}
	// A placement shares its original settings until it customizes them.
	a.create = new(*a.create)

	return a.create
}

func (r *Resource[T]) inheritCreateDefaults(button *Action) {
	if button.label == nil {
		button.Label("New " + r.singularLabel())
	}
	if button.actionSchema == nil {
		button.Schema(r.GetForm())
	}
	label := r.singularLabel()
	if r.titleCaseModelLabel {
		label = str.Title(label)
	}
	button.resourceAction = new(*button.resourceAction)
	button.resourceAction.heading = fixed("Create " + label)
}

func (r *Resource[T]) bindCreate(template *Action) registeredAction {
	action := template.resourceAction
	action.defaults = func(_ *Context, props map[string]any) error {
		// Resolve these only after the new record exists.
		delete(props, "successNotification")
		delete(props, "successNotificationTitle")
		delete(props, "successRedirectUrl")

		return nil
	}
	using, ok := action.using.(func(*Context, *T) error)
	if !ok && action.using != nil {
		panic("filament: Using must match the resource's model type")
	}
	settings := template.createSettings()
	settings.inherit = r.inheritCreateDefaults
	settings.persistence = func(extra map[string]any) *persistentForm {
		mapping := NewModelPersistence[T]().AuthorizeUsing(func(ctx *Context, operation PersistenceOperation) error {
			if operation != PersistenceOperationCreate {
				return auth.Allow(false)
			}

			return action.authorize(ctx)
		})
		for column, value := range extra {
			mapping.Value(column, value)
		}
		if using != nil {
			mapping.CreateUsing(func(ctx *Context, record *T, _ db.Values) error {
				if err := using(ctx, record); err != nil {
					return err
				}
				_, err := r.actionSubjectKey(recordContext(ctx, record))

				return err
			})
		}

		return mapping.form()
	}

	return r.bindResourceAction(template, func(ctx context.Context, _ *T) error {
		return r.AuthorizeCreate(ctx)
	}, Method{writes: true, call: func(*Context, map[string]any) (any, error) {
		return nil, errors.New("filament: creating a record requires a validated form")
	}})
}

func (a *ActionBase[Self]) createModal(modal *modalSettings) error {
	if a.actionSchema.dynamic() {
		return errors.New("filament: a create form needs a fixed schema; put dynamic fields inside a section")
	}
	button := any(a.self).(*Action)
	modal.createAction = button
	if modal.submitActionLabel == nil {
		modal.submitActionLabel = fixed("Create")
	}
	if another := button.GetCreateAnotherAction(); another != nil {
		modal.extraFooterActions = append(slices.Clip(modal.extraFooterActions), another)
	}

	return nil
}

func (a *Action) createForm(key string) *Form {
	if a.create == nil || a.isRegistered == nil || a.actionSchema == nil || a.actionSchema.dynamic() {
		panic("filament: use actions.Lookup for a create action with a fixed schema")
	}
	form := NewForm(key).Schema(a.actionSchema.value).WithoutSuccessNotification().Visible(func(ctx *Context) (bool, error) {
		return resourceAllowed(a.authorizer()(ctx))
	})
	form.createAction = a
	form.persistence = a.create.persistence(nil)

	return form
}

func (f *formSettings) submitCreate(ctx *Context, source *FormState, declared []Component, request *methodRequest, response *methodResponse) error {
	action := *f.createAction
	settings := action.create
	ctx.mount = maps.Clone(ctx.mount)
	if ctx.mount == nil {
		ctx.mount = map[string]any{}
	}
	maps.Copy(ctx.mount, request.Arguments)
	another := request.Arguments["another"] == true
	if another {
		allowed, err := settings.another.Resolve(ctx)
		if err != nil {
			return err
		}
		if !allowed {
			return errForbiddenSurface()
		}
	}
	before := action.before
	action.before = func(ctx *Context) error {
		if settings.afterValidate != nil {
			if err := settings.afterValidate(ctx); err != nil {
				return err
			}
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
	var saved *Context
	action.transaction = true
	action.handler.call = func(writing *Context, _ map[string]any) (any, error) {
		mapping := f.persistence
		if settings.mutate != nil {
			extra := writing.State.All()
			for path := range ctx.State.values() {
				delete(extra, path)
			}
			mapping = settings.persistence(extra)
		}
		if err := mapping.save(writing, declared, false); err != nil {
			return nil, err
		}
		// Keep the saved instance local to the action, not the next draft.
		instance := *writing.subject
		instance.instance = writing.subjectInstance()
		writing.subject = &instance
		saved = writing

		return nil, nil
	}
	if response == nil {
		_, err := runActionTransaction(ctx, func(transaction context.Context) (any, error) {
			here := *ctx
			here.Context = transaction
			here.actionFeedback = &actionOutcome{}
			if err := action.resourceAction.prepare(&here, nil, nil); err != nil {
				return nil, err
			}

			return action.process(&here, action.handler, nil)
		})
		if err == nil && f.createRecord != nil {
			f.createRecord(saved.subjectInstance())
		}

		return err
	}
	result, err := action.execute(ctx, nil)
	if err != nil {
		return err
	}
	response.setResult(result, request.Method)
	if response.Outcome != "" {
		return nil
	}
	request.saved = true
	// Copy the context, since the transaction's rows may still read the old one.
	after := *saved
	after.Context = ctx.Context
	saved = &after
	success := &actionSuccess{}
	response.ActionSuccess = success
	notification, err := createdNotification(saved, action.options)
	if err != nil {
		return err
	}
	if another {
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
		redirect, _ := action.options["successRedirectUrl"].(Prop[string])
		success.RedirectURL, err = redirect.Resolve(saved)
	}
	if err != nil || notification == nil {
		return err
	}

	return notification.Send(ctx.Request())
}

// createdNotification resolves the success popup with the saved record.
func createdNotification(saved *Context, options actionOptions) (*Notification, error) {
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

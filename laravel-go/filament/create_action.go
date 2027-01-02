package filament

import (
	"context"
	"errors"
	"fmt"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/db"
)

type createSettings struct {
	inherit          func(*Action)
	another          Prop[bool]
	configureAnother func(*Action) *Action
	retain           []string
	preserve         func(*Context, map[string]any) (map[string]any, error)
}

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
	if r.source != nil && !r.source.supports(abilityCreate) {
		return auth.Allow(false)
	}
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
	action := NewAction("create").OpenFromURL(true).SuccessNotificationTitle(translated("filament-actions::create.single.notifications.created.title")).Icon(func(ctx *Context) (string, error) {
		if ctx.where.inMenu {
			return HeroiconPlus, nil
		}

		return "", nil
	})
	action.label = nil
	action.save = &saveSettings{}
	action.create = &createSettings{another: fixed(true)}
	action.resourceAction = &resourceAction{
		failure: "filament-actions::create.single.failure",
		builtIn: "actions.NewCreateAction",
		ability: abilityCreate,
	}

	return action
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
	if settings == nil {
		return nil
	}
	if enabled, fixed := settings.another.Value(); fixed && !enabled {
		return nil
	}
	button := NewAction("createAnother").Label(translated("filament-actions::create.single.modal.actions.create_another.label")).Color(ColorGray).Submit().
		Arguments(map[string]any{"another": true}).ResetFormAfterSubmit()
	switch {
	case settings.another.using != nil:
		button.Visible(settings.another.using)
	case settings.another.expr != nil:
		button.Visible(Expression[bool]{node: settings.another.expr})
	}

	return configureFooterAction(button, settings.configureAnother)
}

// GetCreateFormContentComponent builds the create form for a custom create page layout.
func (r *Resource[T]) GetCreateFormContentComponent() (*Form, error) {
	registered := r.action("create")
	if registered.template == nil {
		var err error
		registered, err = NewCreateAction().bindLocal(r, nil)
		if err != nil {
			return nil, err
		}
	} else if registered.template.create == nil || registered.template.resourceAction == nil || registered.template.resourceAction.definition == nil {
		return nil, fmt.Errorf("filament: the registered create action on resource %q must use actions.NewCreateAction()", r.slug)
	}
	action := registered.placement()
	if action.approval != nil {
		return nil, errors.New("filament: a create page cannot run an action that requires approval")
	}
	if action.options["successRedirectUrl"] == nil {
		action.SuccessRedirectURL(func(ctx *Context) (string, error) {
			if edit := r.pages["edit"]; edit != nil && edit.editRecord {
				record, _, err := r.accessibleEditRecord(ctx, "edit")
				if err != nil {
					return "", err
				}
				if record != nil {
					return r.URL().Page("edit").Record(record).Build(ctx)
				}
			}
			if r.parent != nil {
				return returnURL(ctx)
			}
			if allowed, err := canAccessIndex(ctx); err != nil || !allowed {
				return "", err
			}

			return r.URL().Build(ctx)
		})
	}
	cancel := NewAction("cancel").Label(translated("filament-panels::resources/pages/create-record.form.actions.cancel.label")).Color(ColorGray).
		Visible(canAccessIndex).URL(func(ctx *Context) (string, error) { return r.URL().Build(ctx) })
	if r.parent != nil {
		cancel.Visible(canReturn).URL(returnURL)
	}

	form := action.inlineForm(cancel).SubmitActionLabel(translated("filament-panels::resources/pages/create-record.form.actions.create.label"))
	form.usesFreshDefaults = true
	form.requiresRequestID = action.retryable

	return form, nil
}

func (a *Action) inlineForm(cancel *Action) *Form {
	button, _ := a.saveFill()
	form := button.saveForm(a.GetKey(), nil, button.getActionSchema())
	var actions []Component
	if another := a.GetCreateAnotherAction(); another != nil {
		actions = append(actions, another)
	}
	if cancel != nil {
		actions = append(actions, cancel)
	}
	if len(actions) > 0 {
		form.Footer(Start(actions))
	}

	return form
}

func (a *Action) createSettings() *createSettings {
	if a.create == nil {
		panic("filament: this setting requires a create action")
	}
	a.create = new(*a.create)

	return a.create
}

func (r *modelRecords[T]) inheritCreateDefaults(button *Action) {
	if button.label == nil {
		button.Label(func(ctx *Context) (string, error) {
			return localization.Get(ctx, "filament-actions::create.single.label", "label", r.singularLabel()), nil
		})
	}
	button.resourceAction = new(*button.resourceAction)
	button.resourceAction.heading = NewProp[string](func(ctx *Context) (string, error) {
		return localization.Get(ctx, "filament-actions::create.single.modal.heading", "label", r.titleCaseSingularLabel()), nil
	})
}

func (r *modelRecords[T]) bindCreate(template *Action) registeredAction {
	template.createSettings().inherit = r.inheritCreateDefaults

	return r.bindSave(template)
}

// claimCreateForm claims a retryable create form's submission by its state
// and arguments before any upload is stored. API writes claim raw attributes.
func claimCreateForm(binding receiptBinding[map[string]any, any]) Method {
	return Method{call: func(ctx *Context, state map[string]any) (any, error) {
		identity, err := binding.identity(ctx)
		if err != nil {
			return nil, err
		}
		id, _ := ctx.mount["requestId"].(string)
		key, err := receiptKey(ctx, identity.Scope, id)
		if err != nil {
			return nil, err
		}
		if _, err := binding.guard(db.Writer(ctx), ActionRequest[map[string]any]{ID: id, Input: &state}); err != nil {
			return nil, err
		}
		row, fresh, err := claimReceipt(ctx, key, identity, []any{state, ctx.mount}, "unknown", false)
		if err != nil {
			return nil, err
		}
		if !fresh {
			return &actionAttempt{previous: ActionReceipt{ID: id, Outcome: row.Outcome}}, nil
		}

		return &actionAttempt{id: row.ID}, nil
	}}
}

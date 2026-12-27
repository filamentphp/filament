package filament

import (
	"context"
	"slices"

	"go.laravel.com/str"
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
	action.save = &saveSettings{}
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

func (a *Action) createSettings() *createSettings {
	if a.create == nil {
		panic("filament: this setting requires a create action")
	}
	a.create = new(*a.create)

	return a.create
}

func (r *Resource[T]) inheritCreateDefaults(button *Action) {
	if button.label == nil {
		button.Label("New " + r.singularLabel())
	}
	label := r.singularLabel()
	if r.titleCaseModelLabel {
		label = str.Title(label)
	}
	button.resourceAction = new(*button.resourceAction)
	button.resourceAction.heading = fixed("Create " + label)
}

func (r *Resource[T]) bindCreate(template *Action) registeredAction {
	template.createSettings().inherit = r.inheritCreateDefaults

	return r.bindSave(template)
}

package filament

import (
	"context"
	"errors"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/db"
	"go.laravel.com/str"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

type checkRelationshipOwnership func() error

func init() {
	fields.BindRelationshipAction = func(action any, parent, related reflect.Type, name, verb string, build func() *fields.RecordSelect) {
		button := action.(*Action)
		prefix := "filament-actions::" + verb + ".single."
		past := map[string]string{"attach": "attached", "detach": "detached", "associate": "associated", "dissociate": "dissociated"}[verb]
		button.Label(translated(prefix + "label")).Color(ColorGray).Modal(func(modal *Modal) { modal.Width(WidthLarge) }).
			SuccessNotificationTitle(translated(prefix + "notifications." + past + ".title"))
		if verb == "detach" || verb == "dissociate" {
			button.Color(ColorDanger).Icon(HeroiconXMark)
		}
		button.requiresRecordLock = true
		button.resourceAction = &resourceAction{
			failure: prefix + "notifications.failed.title",
			builtIn: "actions.New" + str.UpperFirst(verb) + "Action",
			ability: abilityRelationship,
			heading: NewProp[string](func(ctx *Context) (string, error) {
				return localization.Get(ctx, prefix+"modal.heading", "label", str.Headline(str.Singular(name))), nil
			}),
			buildPicker: func(template *Action) (reflect.Type, *fields.RecordSelect) {
				if name == "" {
					panic("filament: provide a relationship name")
				}
				if using := template.resourceAction.using; using != nil && reflect.TypeOf(using).In(1) != reflect.PointerTo(related) {
					panic("filament: Using must match the relationship's related model")
				}

				return parent, build()
			},
		}
	}
}

// RunRelationship submits the registered relationship action's form without a page.
func (a *Action) RunRelationship[T any](ctx context.Context, resource *Resource[T], key any, data map[string]any) (bool, error) {
	return a.runRelationship(ctx, resource, key, data, nil, nil)
}

// RunRelationshipWithReadIdentifier checks a previous read of the parent as well.
func (a *Action) RunRelationshipWithReadIdentifier[T any](ctx context.Context, resource *Resource[T], key any, data map[string]any, identifier string) (bool, error) {
	return a.runRelationship(ctx, resource, key, data, &identifier, nil)
}

func (a *resourceAction) configureRelationshipModal(modal *modalSettings, triggerColor *Prop[Color]) {
	verb := a.picker.Verb
	submit := "filament-actions::" + verb + ".single.modal.actions." + verb
	modal.actionSubject = a.subject
	modal.defaultSubmitActionLabel = submit + ".label"
	if !a.picker.Linking() {
		return
	}
	modal.primarySubmitForGrayTrigger(triggerColor)
	another := a.picker.Another.(Prop[bool])
	if enabled, fixed := another.Value(); fixed && !enabled {
		return
	}
	button := NewAction(verb + "Another").Label(translated(submit + "_another.label")).Color(ColorGray).
		Visible(another.Resolve).Submit().Arguments(map[string]any{"another": true}).ResetFormAfterSubmit()
	modal.extraFooterActions = append(slices.Clip(modal.extraFooterActions), button)
}

func (r *modelRecords[T]) bindRelationshipAction(template *Action, parent reflect.Type, picker *fields.RecordSelect) registeredAction {
	if parent != reflect.TypeFor[T]() {
		panic("filament: the relationship parent must match the resource's model type")
	}
	if template.approval != nil {
		panic("filament: relationship actions cannot request approval without binding the selected keys")
	}
	field := picker.Field.(Field)
	if err := field.Validate(); err != nil {
		panic(err)
	}
	if template.actionSchema == nil {
		template.Schema(NewSchema(field))
	}
	if attributes := picker.PivotAttributes.([]*Attribute); len(attributes) != 0 {
		picker.ValidatePivotData = func(ctx context.Context, join any, data map[string]any) (db.Values, error) {
			here := ctx.(*Context)

			// An attach form puts pivot values beside the record select.
			return validatedPivotData(here, here.subjectInstance(), join, attributes, data, func(name string) string { return name }, here.actionInputPaths, false)
		}
	}
	action := template.resourceAction
	action.picker = picker
	// Changing a relationship edits the parent record.
	authorize := func(ctx context.Context, record *T) error {
		if r.host == nil {
			return nil
		}
		if err := r.host.AuthorizeView(ctx, record); err != nil {
			return err
		}

		return r.host.AuthorizeEdit(ctx, record)
	}
	registered := r.bindResourceAction(template, authorize, Method{writes: true, call: func(ctx *Context, data map[string]any) (any, error) {
		if ctx.mount["another"] == true {
			allowed, err := picker.Another.(Prop[bool]).Resolve(ctx)
			if err != nil {
				return nil, err
			}
			if !picker.Linking() || !allowed {
				return nil, errForbiddenSurface(ctx)
			}
		}
		parent := *ctx.subjectInstance().(*T)
		checkRelated, err := picker.Change(ctx, data, action.using)
		if errors.Is(err, ErrInvalidOption) {
			var invalid validation.Errors
			invalid.Add("recordId", localization.Get(ctx, picker.InvalidOptionKey()))

			return nil, &web.InputError{Fields: invalid}
		}
		tenant, _ := ctx.Value(tenantKey{}).(*identifiedTenant)
		if err != nil || tenant == nil {
			return nil, err
		}
		// The changed link may itself provide tenant ownership on either side.
		return checkRelationshipOwnership(func() error {
			var ownership *tenantOwnership[T]
			var err error
			if r.host == nil {
				ownership, err = scopedOwnership[T](ctx)
			} else {
				ownership, err = r.host.tenantOwnership(ctx)
			}
			if err != nil {
				return err
			}
			if err := ownership.check(ctx, &parent, true); err != nil {
				return err
			}
			if _, scoped := tenant.panel.tenancy.scopedModels[picker.Related]; scoped {
				return checkRelated()
			}

			return nil
		}), nil
	}})
	if api := template.api; api != nil {
		if _, ok := api.inputUsing.(func(context.Context, *T, map[string]any) (map[string]any, error)); api.inputUsing != nil && !ok {
			panic("filament: relationship action InputUsing must return map[string]any for the parent model")
		}
		if api.resultType != nil && api.resultType != reflect.TypeFor[bool]() {
			panic("filament: relationship action ResultUsing requires a bool result")
		}
		registered.binding.runAPI = func(ctx context.Context, key string, input map[string]any, identifier *string, _ string) (actionAPIResult, error) {
			var output actionAPIResult
			completed, err := action.definition.runRelationship(ctx, r.host, key, input, identifier, &output)
			if err == nil {
				_, err = output.project(ctx, template, completed)
			}

			return output, err
		}
	}

	return registered
}

func (a *Action) runRelationship[T any](ctx context.Context, resource *Resource[T], key any, data map[string]any, identifier *string, output *actionAPIResult) (bool, error) {
	registered := resource.action(a.GetKey())
	template := registered.template
	if key == nil || template == nil || template.resourceAction == nil || template.resourceAction.ability != abilityRelationship || a.resourceAction == nil {
		return false, errors.New("filament: expected a registered relationship action")
	}
	button := template
	if a != template.resourceAction.definition {
		if a.lookup == nil || a.lookup.template != template || a.actionSchema == nil {
			return false, errors.New("filament: expected a relationship action from this resource")
		}
		button = a
	}

	record, err := button.submitRelationship[T](ctx, registered, key, data, identifier, output)

	return record != nil, err
}

func (button *Action) submitRelationship[T any](ctx context.Context, registered registeredAction, key any, data map[string]any, identifier *string, output *actionAPIResult) (*T, error) {
	template := registered.template

	return runActionTransaction(ctx, func(transaction context.Context) (*T, error) {
		here := newContext(withActionMemo(transaction), nil)
		if err := template.resourceAction.prepare(here, key, identifier); err != nil {
			return nil, err
		}
		if button.authorize != nil {
			if err := button.authorize(here); err != nil {
				return nil, err
			}
		}
		record := here.subjectInstance().(*T)
		var err error
		if output != nil {
			if template.api.inputUsing != nil {
				data, err = actionInput[T, map[string]any](here, record, template, data)
			} else {
				data, err = template.api.mapInput(here, data)
			}
			if err != nil {
				return nil, err
			}
		}
		if output == nil || template.api.inputUsing != nil {
			// Direct callers and input mappers may supply typed lists instead of decoded JSON.
			data, err = wire.Object(data)
			if err != nil {
				return nil, err
			}
		}
		schema, err := button.actionSchema.Resolve(here)
		if err != nil {
			return nil, err
		}
		form := NewForm("form").Subject(NewSubject[T]().ResolveUsing(func(*Context) (*T, error) { return record, nil })).Schema(schema).SubmitDirectly(true)
		form.submitUsing = func(ctx *Context) (any, error) {
			// Direct calls can supply allowed pivot attributes without building a
			// field. Never put back a value filtered out by an actual field.
			for _, attribute := range template.resourceAction.picker.PivotAttributes.([]*Attribute) {
				value, supplied := data[attribute.name]
				if _, submitted := ctx.State.values()[attribute.name]; !supplied || submitted {
					continue
				}
				if output != nil || len(ctx.where.tree.fieldsAt(attribute.name)) != 0 {
					return nil, wire.InvalidArguments(attribute.name, localization.Get(ctx, "filament-forms::validation.form.unauthorized"))
				}
				ctx.State.Set(attribute.name, value)
			}
			here.State = ctx.State
			if output != nil {
				output.started = true
				here.actionFeedback = &output.feedback
			} else {
				here.actionFeedback = &actionOutcome{}
			}

			return button.process(here, registered.method, ctx.State.All())
		}
		if err := form.submitOnce(here, "form", data); err != nil {
			if value, _ := data["recordId"].(string); value != "" && !template.resourceAction.picker.Linking() {
				if invalid, ok := errors.AsType[*web.InputError](err); ok && len(invalid.Fields.Messages("recordId")) != 0 {
					return nil, resourceActionFailure{cause: err}
				}
			}

			return nil, err
		}
		if here.actionFeedback.outcome != "" {
			return nil, nil
		}

		return record, nil
	})
}

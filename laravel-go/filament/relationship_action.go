package filament

import (
	"context"
	"errors"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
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
			bind: func(source ActionSource, template *Action) registeredAction {
				resource, ok := source.(interface {
					bindRelationshipAction(*Action, reflect.Type, *fields.RecordSelect) registeredAction
				})
				if !ok || name == "" {
					panic("filament: register a named relationship on its parent resource")
				}
				if using := template.resourceAction.using; using != nil && reflect.TypeOf(using).In(1) != reflect.PointerTo(related) {
					panic("filament: Using must match the relationship's related model")
				}

				return resource.bindRelationshipAction(template, parent, build())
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
	// Only replace the gray inherited from the default trigger, not a custom color.
	if triggerColor != nil && triggerColor.value == ColorGray {
		build := modal.submitButton
		modal.submitButton = func(label string) ActionGroupItem {
			button := build(label)
			if action, ok := button.(*Action); ok && action.color == nil {
				action.Color(ColorPrimary)
			}

			return button
		}
	}
	another := a.picker.Another.(Prop[bool])
	if enabled, fixed := another.Value(); fixed && !enabled {
		return
	}
	button := NewAction(verb + "Another").Label(translated(submit + "_another.label")).Color(ColorGray).
		Visible(another.Resolve).Submit().Arguments(map[string]any{"another": true}).ResetFormAfterSubmit()
	modal.extraFooterActions = append(slices.Clip(modal.extraFooterActions), button)
}

func (r *Resource[T]) bindRelationshipAction(template *Action, parent reflect.Type, picker *fields.RecordSelect) registeredAction {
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
	action := template.resourceAction
	action.picker = picker
	registered := r.bindResourceAction(template, r.AuthorizeView, Method{writes: true, call: func(ctx *Context, data map[string]any) (any, error) {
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
		checkRelated, err := picker.Change(ctx, data["recordId"], action.using)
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
			if r.isScopedToTenant {
				ownership, err := ownershipFor[T](tenant, r.ownership)
				if err != nil {
					return err
				}
				if err := ownership.check(ctx, &parent, true); err != nil {
					return err
				}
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
			completed, err := action.definition.runRelationship(ctx, r, key, input, identifier, &output)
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

	return runActionTransaction(ctx, func(transaction context.Context) (bool, error) {
		// A caller may already have a form with the same key in this request.
		previous := memoOf(transaction)
		transaction = withMemo(transaction)
		if previous != nil {
			memo := memoOf(transaction)
			memo.request, memo.panel, memo.page = previous.request, previous.panel, previous.page
		}
		here := newContext(transaction, nil)
		if err := template.resourceAction.prepare(here, key, identifier); err != nil {
			return false, err
		}
		if button.authorize != nil {
			if err := button.authorize(here); err != nil {
				return false, err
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
				return false, err
			}
		}
		if output == nil || template.api.inputUsing != nil {
			// Direct callers and input mappers may supply typed lists instead of decoded JSON.
			data, err = wire.Object(data)
			if err != nil {
				return false, err
			}
		}
		schema, err := button.actionSchema.Resolve(here)
		if err != nil {
			return false, err
		}
		form := NewForm("form").Subject(NewSubject[T]().ResolveUsing(func(*Context) (*T, error) { return record, nil })).Schema(schema).SubmitDirectly(true)
		form.submitUsing = func(ctx *Context) (any, error) {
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
					return false, resourceActionFailure{cause: err}
				}
			}

			return false, err
		}

		return here.actionFeedback.outcome == "", nil
	})
}

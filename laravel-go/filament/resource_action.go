package filament

import (
	"context"
	"errors"
	"fmt"
	"reflect"

	"go.laravel.com/auth"
	"go.laravel.com/db"
)

const missingActionRecord = "This record is no longer available."

// The resource supplies the native model type at registration, so the action
// definition can be reused across resources without repeating that type.
type resourceAction struct {
	definition *Action
	bind       func(ActionSource, *Action) registeredAction
	using      any
	subject    *Subject
	authorize  func(*Context) error
	prepare    func(*Context, any, *string) error
	defaults   func(*Context, map[string]any) error
	heading    anyProp
	failure    string
	// builtIn names the constructor of the built-in operation, for inspection.
	builtIn string
	// ability is the resource authorization the built-in operation checks.
	ability resourceAbility
}

// resourceAbility is the resource authorization a built-in action checks.
type resourceAbility int

const (
	abilityCreate resourceAbility = iota + 1
	abilityDelete
)

// Using replaces a built-in operation without replacing its policy or hooks.
func (a *Action) Using[T any](using func(*Context, *T) error) *Action {
	if a.resourceAction == nil || a.isRegistered != nil || using == nil {
		panic("filament: set Using on the resource action definition with a non-nil callback")
	}
	a.resourceAction.using = using

	return a
}

// WithoutUsing restores the built-in operation.
func (a *Action) WithoutUsing() *Action {
	if a.resourceAction == nil || a.isRegistered != nil {
		panic("filament: set WithoutUsing on the resource action definition")
	}
	a.resourceAction.using = nil

	return a
}

// Run invokes a registered, built-in record action without its UI.
func (a *Action) Run[T any](ctx context.Context, resource *Resource[T], key any) (bool, error) {
	return a.runResourceAction(ctx, resource, key, nil)
}

// RunWithReadIdentifier also requires the current record to match a previous read.
func (a *Action) RunWithReadIdentifier[T any](ctx context.Context, resource *Resource[T], key any, identifier string) (bool, error) {
	return a.runResourceAction(ctx, resource, key, &identifier)
}

func (a *Action) runResourceAction(ctx context.Context, source ActionSource, key any, identifier *string) (bool, error) {
	registered := source.action(a.GetKey())
	template := registered.template
	if template == nil || template.resourceAction == nil || template.resourceAction.definition != a || template.requiresRecordLock != (key != nil) {
		return false, fmt.Errorf("filament: expected a registered record action and key for %q", a.GetKey())
	}

	return runActionTransaction(ctx, func(ctx context.Context) (bool, error) {
		here := newContext(ctx, nil)
		here.actionFeedback = &actionOutcome{}
		if err := template.resourceAction.prepare(here, key, identifier); err != nil {
			return false, err
		}
		_, err := template.process(here, registered.method, nil)

		return err == nil && here.actionFeedback.outcome == "", err
	})
}

func (a *Action) registerResourceAction(source ActionSource) registeredAction {
	if a.api != nil {
		panic("filament: API requires a shared record handler")
	}
	template := a.snapshot()
	template.resourceAction = new(*a.resourceAction)
	template.resourceAction.definition = a

	return template.resourceAction.bind(source, template)
}

func (r *Resource[T]) bindResourceAction(template *Action, policy func(context.Context, *T) error, handler Method) registeredAction {
	action := template.resourceAction
	registered := registeredAction{template: template, owner: r, method: handler}
	if template.requiresRecordLock {
		registered.binding = &recordBinding{required: template.requiresReadIdentifier, identifier: r.actionIdentifier}
		action.subject = NewSubject[T]()
		action.subject.resolverType = reflect.TypeFor[T]()
		action.subject.resolve = func(ctx *Context) (any, error) {
			if r.pageRecordKey(ctx) == "" || auth.ID(ctx) == "" {
				return nil, nil
			}
			query, err := r.query(ctx, nil, nil)
			if err != nil {
				return nil, err
			}
			record, err := query.FromRoute(ctx.Request(), "record")
			if db.IsNotFound(err) {
				return nil, nil
			}

			return &record, err
		}
	}
	action.authorize = func(ctx *Context) error {
		if auth.ID(ctx) == "" {
			return auth.Allow(false)
		}
		if err := r.AuthorizeViewAny(ctx); err != nil {
			return err
		}
		if !template.requiresRecordLock {
			return policy(ctx, nil)
		}
		if _, err := r.actionSubjectKey(ctx); err != nil {
			return auth.Allow(false)
		}

		return policy(ctx, ctx.subjectInstance().(*T))
	}
	action.prepare = func(ctx *Context, key any, identifier *string) error {
		if err := checkAction(ctx, r, template); err != nil {
			return err
		}
		if err := r.AuthorizeViewAny(ctx); err != nil {
			return err
		}
		if !template.requiresRecordLock {
			return policy(ctx, nil)
		}
		if template.requiresReadIdentifier && r.version == nil {
			return errors.New("filament: configure ReadIdentifierUsing on the resource")
		}
		if key == nil {
			var err error
			key, err = r.actionSubjectKey(ctx)
			if err != nil {
				return err
			}
		}
		record, err := r.actionRecord(ctx, key, template, identifier)
		if err != nil {
			return err
		}
		if err := policy(ctx, &record); err != nil {
			return err
		}
		if ctx.subject != nil {
			ctx.subject = ctx.subject.parent
		}
		ctx.subject = recordContext(ctx, &record).subject

		return nil
	}

	return registered
}

func (r *Resource[T]) pageRecordKey(ctx *Context) string {
	if resource, _ := ctx.ResourcePage(); resource == r && ctx.Request() != nil {
		return ctx.Request().PathValue("record")
	}

	return ""
}

type resourceActionFailure struct{ cause error }

func (e resourceActionFailure) Error() string        { return e.cause.Error() }
func (e resourceActionFailure) Unwrap() error        { return e.cause }
func (e resourceActionFailure) Is(target error) bool { return target == ErrActionFailed }

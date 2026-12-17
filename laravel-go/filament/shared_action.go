package filament

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/auth"
)

// ActionSource is a panel or resource with named actions.
type ActionSource interface {
	action(name string) registeredAction
}

type actionRegistry map[string]registeredAction

func (r actionRegistry) action(name string) registeredAction { return r[name] }

// RegisteredAction is an action or typed handler accepted by a panel or resource.
type RegisteredAction interface {
	registration(ActionSource) registeredAction
}

// The registry holds the UI settings. Callers keep the typed handler for Run.
type registeredAction struct {
	template *Action
	method   Method
	owner    ActionSource
}

// Actions replaces the resource's named actions without adding routes.
func (r *Resource[T]) Actions(actions ...RegisteredAction) *Resource[T] {
	r.actionRegistry = registerActions(r, actions)

	return r
}

// Actions replaces the panel's named actions without adding routes.
func (p *Panel) Actions(actions ...RegisteredAction) *Panel {
	p.actionRegistry = registerActions(p, actions)

	return p
}

func registerActions(source ActionSource, actions []RegisteredAction) actionRegistry {
	registry := make(actionRegistry, len(actions))
	for _, action := range actions {
		registered := action.registration(source)
		name := registered.template.GetKey()
		if strings.TrimSpace(name) == "" || registry[name].template != nil {
			panic("filament: each action needs a unique, non-empty name")
		}
		registry[name] = registered
	}

	return registry
}

// LookupAction returns a fresh UI placement of a resource or panel action.
func LookupAction(source ActionSource, name string) (*Action, error) {
	registered := source.action(name)
	if registered.template == nil {
		return nil, fmt.Errorf("filament: unknown action %q", name)
	}
	action := registered.template.snapshot()
	if registered.method.call != nil {
		action.Action(registered.method)
		action.isRegistered = registered.isRegistered
	}

	return action, nil
}

func (r registeredAction) isRegistered(ctx *Context) bool {
	if panel, ok := r.owner.(*Panel); ok {
		request := memoOf(ctx)
		for request.owner != nil {
			request = memoOf(request.owner)
		}
		if request.panel != panel {
			return false
		}
	}

	return r.owner.action(r.template.GetKey()).template == r.template
}

func (a *Action) registration(ActionSource) registeredAction {
	if a.isRegistered != nil {
		// A UI placement is already bound to another registration's query.
		panic("filament: register the shared handler, not a copy from actions.Lookup")
	}

	return registeredAction{template: a.snapshot()}
}

func (a *Action) snapshot() *Action {
	copy := *a
	copy.self, copy.owner = &copy, &copy
	copy.trigger = cloneTrigger(a.trigger)
	copy.defaultTrigger = cloneTrigger(a.defaultTrigger)
	copy.options = maps.Clone(a.options)
	copy.surfaces = maps.Clone(a.surfaces)
	for name, modal := range a.surfaces {
		settings := *modal
		settings.options = maps.Clone(modal.options)
		copy.surfaces[name] = &settings
	}
	copy.extraAttributes = slices.Clip(a.extraAttributes)

	return &copy
}

func checkAction(ctx context.Context, source ActionSource, template *Action) error {
	registered := source.action(template.GetKey())
	if registered.template != template || registered.owner.action(template.GetKey()).template != template {
		return fmt.Errorf("filament: this action %q is not registered here", template.GetKey())
	}
	// Background jobs may have no guard at all until they call auth.WithUser.
	if auth.ID(ctx) == "" {
		return auth.ErrUnauthenticated
	}

	return nil
}

type recordHandler[T, Input, Result any] struct {
	template *Action
	call     func(context.Context, *T, Input) (Result, error)
}

// Handler attaches a typed operation to a resource action. Run fetches a fresh
// record in the resource scope. The handler must authorize and validate the write.
func (a *Action) Handler[T, Input, Result any](call func(context.Context, *T, Input) (Result, error)) *recordHandler[T, Input, Result] {
	if call == nil {
		panic("filament: Handler takes a callback, not nil")
	}

	return &recordHandler[T, Input, Result]{a.snapshot(), call}
}

func (h *recordHandler[T, Input, Result]) Run(ctx context.Context, resource *Resource[T], key any, input Input) (Result, error) {
	var zero Result
	if err := checkAction(ctx, resource, h.template); err != nil {
		return zero, err
	}
	record, err := resource.findModel(ctx, key)
	if err != nil {
		return zero, err
	}

	return h.call(ctx, &record, input)
}

func (h *recordHandler[T, Input, Result]) registration(source ActionSource) registeredAction {
	resource, ok := source.(*Resource[T])
	if !ok {
		panic(fmt.Sprintf("filament: action %q needs a resource for %v", h.template.GetKey(), reflect.TypeFor[T]()))
	}
	method := NewWriteMethod(func(ctx *Context, input Input) (any, error) {
		subject, err := ctx.Subject[T]()
		if err != nil {
			return nil, err
		}
		var key reflect.Value
		if subject != nil {
			key = resource.key.Value(reflect.ValueOf(subject).Elem())
		}
		if !key.IsValid() || key.IsZero() {
			return nil, errors.New("filament: a record action needs a saved model subject")
		}
		_, err = h.Run(ctx.Context, resource, key.Interface(), input)

		return nil, err
	})

	return registeredAction{h.template, method, source}
}

type recordOnlyHandler[T, Result any] struct {
	*recordHandler[T, struct{}, Result]
}

// RecordHandler attaches an operation that needs a scoped record but no input.
func (a *Action) RecordHandler[T, Result any](call func(context.Context, *T) (Result, error)) *recordOnlyHandler[T, Result] {
	if call == nil {
		panic("filament: RecordHandler takes a callback, not nil")
	}

	return &recordOnlyHandler[T, Result]{a.Handler(func(ctx context.Context, record *T, _ struct{}) (Result, error) {
		return call(ctx, record)
	})}
}

func (h *recordOnlyHandler[T, Result]) Run(ctx context.Context, resource *Resource[T], key any) (Result, error) {
	return h.recordHandler.Run(ctx, resource, key, struct{}{})
}

type inputHandler[Input, Result any] struct {
	template *Action
	call     func(context.Context, Input) (Result, error)
}

// InputHandler attaches an operation that takes input but no record.
func (a *Action) InputHandler[Input, Result any](call func(context.Context, Input) (Result, error)) *inputHandler[Input, Result] {
	if call == nil {
		panic("filament: InputHandler takes a callback, not nil")
	}

	return &inputHandler[Input, Result]{a.snapshot(), call}
}

func (h *inputHandler[Input, Result]) Run(ctx context.Context, source ActionSource, input Input) (Result, error) {
	if err := checkAction(ctx, source, h.template); err != nil {
		var zero Result

		return zero, err
	}

	return h.call(ctx, input)
}

func (h *inputHandler[Input, Result]) registration(source ActionSource) registeredAction {
	method := NewWriteMethod(func(ctx *Context, input Input) (any, error) {
		_, err := h.Run(ctx.Context, source, input)

		return nil, err
	})

	return registeredAction{h.template, method, source}
}

type contextHandler[Result any] struct {
	*inputHandler[struct{}, Result]
}

// ContextHandler attaches an operation that takes only the caller's context.
func (a *Action) ContextHandler[Result any](call func(context.Context) (Result, error)) *contextHandler[Result] {
	if call == nil {
		panic("filament: ContextHandler takes a callback, not nil")
	}

	return &contextHandler[Result]{a.InputHandler(func(ctx context.Context, _ struct{}) (Result, error) {
		return call(ctx)
	})}
}

func (h *contextHandler[Result]) Run(ctx context.Context, source ActionSource) (Result, error) {
	return h.inputHandler.Run(ctx, source, struct{}{})
}

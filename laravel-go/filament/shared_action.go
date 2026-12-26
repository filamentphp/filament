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
	template  *Action
	method    Method
	owner     ActionSource
	binding   *recordBinding
	receipts  *receiptMethods
	proposals *proposalBinding
	// handler names the application function a typed handler runs.
	handler string
}

type recordBinding struct {
	required   bool
	identifier func(*Context) (string, error)
	checked    func(*Context, string) (Method, error)
	runAPI     func(context.Context, string, map[string]any, *string) (any, error)
	attemptAPI func(context.Context, string, map[string]any, *string, string) (ActionReceipt, error)
}

// Actions replaces the resource's named actions.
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
		if registered.template.requiresReadIdentifier && registered.binding == nil {
			panic("filament: RequiresReadIdentifier needs a shared record handler")
		}
		if registered.template.proposals != nil && registered.proposals == nil {
			panic(fmt.Sprintf("filament: action %q with proposals needs a shared record handler with input", name))
		}
		if registered.template.IsRetryable() && registered.receipts == nil {
			panic(fmt.Sprintf("filament: retryable action %q requires a resource handler with AuthorizeResultUsing", name))
		}
		registered.template.registered = true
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
	action.lookup = &actionLookup{source: source, name: name}
	action.api = nil
	action.requiresReadIdentifier = false
	if registered.method.call != nil {
		action.Action(registered.method)
		action.resourceAction = registered.template.resourceAction
		action.requiresRecordLock = registered.template.requiresRecordLock
		action.isRegistered = registered.isRegistered
		action.recordBinding = registered.binding
		action.receipts = registered.receipts
		action.proposalBinding = registered.proposals
	}
	if action.create != nil {
		action.create.inherit(action)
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

func (a *Action) registration(source ActionSource) registeredAction {
	if a.isRegistered != nil {
		// A UI placement is already bound to another registration's query.
		panic("filament: register the shared handler, not a copy from actions.Lookup")
	}
	if a.resourceAction != nil {
		return a.registerResourceAction(source)
	}

	return registeredAction{template: a.snapshot()}
}

func (a *Action) snapshot() *Action {
	copy := *a
	copy.self, copy.owner = &copy, &copy
	if a.api != nil {
		copy.api = new(*a.api)
	}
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
	name     string
	call     func(context.Context, *T, Input) (Result, error)
	guard    func(context.Context, *T, ActionRequest[Input]) error
	project  func(Result) map[string]any
}

// Handler attaches a typed operation to a resource action. Run fetches a fresh
// record in the resource scope. The handler must authorize and validate the write.
func (a *Action) Handler[T, Input, Result any](call func(context.Context, *T, Input) (Result, error)) *recordHandler[T, Input, Result] {
	if call == nil {
		panic("filament: Handler takes a callback, not nil")
	}

	return &recordHandler[T, Input, Result]{template: a.snapshot(), name: functionName(call), call: call}
}

func (h *recordHandler[T, Input, Result]) Run(ctx context.Context, resource *Resource[T], key any, input Input) (Result, error) {
	return h.run(ctx, resource, key, nil, false, func(context.Context, *T) (Input, error) { return input, nil })
}

func (h *recordHandler[T, Input, Result]) RunWithReadIdentifier(ctx context.Context, resource *Resource[T], key any, input Input, identifier string) (Result, error) {
	return h.run(ctx, resource, key, &identifier, false, func(context.Context, *T) (Input, error) { return input, nil })
}

func (h *recordHandler[T, Input, Result]) run(ctx context.Context, resource *Resource[T], key any, identifier *string, viaAPI bool, prepare func(context.Context, *T) (Input, error)) (Result, error) {
	var zero Result
	if err := checkAction(ctx, resource, h.template); err != nil {
		return zero, err
	}
	if h.template.requiresReadIdentifier && resource.version == nil {
		return zero, errors.New("filament: configure ReadIdentifierUsing on the resource")
	}
	check := h.template.requiresReadIdentifier || identifier != nil
	run := func(ctx context.Context) (Result, error) {
		record, err := resource.actionRecord(ctx, key, h.template, identifier)
		if err != nil {
			return zero, err
		}
		input, err := prepare(ctx, &record)
		if err != nil {
			return zero, err
		}

		return h.binding(resource).invoke(ctx, key, "", func(ctx context.Context) (Result, error) {
			return h.call(ctx, &record, input)
		})
	}
	// A rejected API request must not leave writes behind, even without a freshness check.
	if viaAPI || check {
		return runActionTransaction(ctx, run)
	}

	return run(ctx)
}

func (h *recordHandler[T, Input, Result]) registration(source ActionSource) registeredAction {
	resource, ok := source.(*Resource[T])
	if !ok {
		panic(fmt.Sprintf("filament: action %q needs a resource for %v", h.template.GetKey(), reflect.TypeFor[T]()))
	}
	method := NewWriteMethod(func(ctx *Context, input Input) (any, error) {
		key, err := resource.actionSubjectKey(ctx)
		if err != nil {
			return nil, err
		}

		return pageHandlerResult(h.Run(ctx.Context, resource, key, input))
	})
	binding := &recordBinding{
		required:   h.template.requiresReadIdentifier,
		identifier: resource.actionIdentifier,
		checked: func(ctx *Context, identifier string) (Method, error) {
			if err := checkAction(ctx, resource, h.template); err != nil {
				return Method{}, err
			}
			key, err := resource.actionSubjectKey(ctx)
			if err != nil {
				return Method{}, err
			}
			record, err := resource.actionRecord(ctx, key, h.template, &identifier)
			if err != nil {
				return Method{}, err
			}

			return NewWriteMethod(func(ctx *Context, input Input) (any, error) {
				return pageHandlerResult(h.binding(resource).invoke(ctx.Context, key, "", func(ctx context.Context) (Result, error) {
					return h.call(ctx, &record, input)
				}))
			}), nil
		},
	}
	if api := h.template.api; api != nil {
		if _, ok := api.inputUsing.(func(context.Context, *T, map[string]any) (Input, error)); api.inputUsing != nil && !ok {
			panic("filament: InputUsing must match the handler's record and input types")
		}
		if api.resultType != nil && api.resultType != reflect.TypeFor[Result]() {
			panic("filament: ResultUsing must match the handler's result type")
		}
		binding.runAPI = func(ctx context.Context, key string, raw map[string]any, identifier *string) (any, error) {
			return h.run(ctx, resource, key, identifier, true, func(ctx context.Context, record *T) (Input, error) {
				return actionInput[T, Input](ctx, record, h.template, raw)
			})
		}
		binding.attemptAPI = func(ctx context.Context, key string, raw map[string]any, identifier *string, id string) (ActionReceipt, error) {
			return h.binding(resource).attempt(ctx, key, ActionRequest[Input]{ID: id, APIInput: raw}, identifier)
		}
	}

	registered := registeredAction{template: h.template, method: method, owner: source, binding: binding, receipts: h.binding(resource).methods(resource.actionSubjectKey), handler: h.name}
	if settings := h.template.proposals; settings != nil {
		schema := settings.check(reflect.TypeFor[T](), h.template.actionSchema)
		if h.template.requiresReadIdentifier {
			// Applying compares the locked record with the reviewed values instead.
			panic(fmt.Sprintf("filament: action %q with proposals can't require a read identifier", h.template.GetKey()))
		}
		binding := &proposalBinding{
			name: h.template.GetKey(), settings: settings, schema: schema,
			subject: func(ctx *Context) (*proposalSubject, error) {
				key, err := resource.actionSubjectKey(ctx)
				if err != nil {
					return nil, nil
				}
				record, err := resource.findViewableRecord(ctx, key)
				if err != nil || record == nil {
					return nil, err
				}
				scope, err := resource.proposalScope(ctx, record)
				if err != nil {
					return nil, err
				}

				return &proposalSubject{ctx: recordContext(ctx, record), record: record, scope: scope}, nil
			},
		}
		binding.form = func(ctx *Context) (*Form, error) { return suggestionForm(resource, binding, ctx) }
		registered.proposals = binding
	}

	return registered
}

func (r *Resource[T]) actionSubjectKey(ctx *Context) (any, error) {
	subject, err := ctx.Subject[T]()
	if err != nil {
		return nil, err
	}
	var key reflect.Value
	if subject != nil {
		key = r.key.Value(reflect.ValueOf(subject).Elem())
	}
	if !key.IsValid() || key.IsZero() {
		return nil, errors.New("filament: a record action needs a saved model subject")
	}

	return key.Interface(), nil
}

func (r *Resource[T]) actionIdentifier(ctx *Context) (string, error) {
	subject, err := ctx.Subject[T]()
	if err != nil || subject == nil {
		return "", err
	}

	return r.readIdentifier(ctx, subject)
}

type recordOnlyHandler[T, Result any] struct {
	*recordHandler[T, struct{}, Result]
}

// RecordHandler attaches an operation that needs a scoped record but no input.
func (a *Action) RecordHandler[T, Result any](call func(context.Context, *T) (Result, error)) *recordOnlyHandler[T, Result] {
	if call == nil {
		panic("filament: RecordHandler takes a callback, not nil")
	}

	handler := a.Handler(func(ctx context.Context, record *T, _ struct{}) (Result, error) {
		return call(ctx, record)
	})
	handler.name = functionName(call)

	return &recordOnlyHandler[T, Result]{handler}
}

func (h *recordOnlyHandler[T, Result]) Run(ctx context.Context, resource *Resource[T], key any) (Result, error) {
	return h.recordHandler.Run(ctx, resource, key, struct{}{})
}

func (h *recordOnlyHandler[T, Result]) RunWithReadIdentifier(ctx context.Context, resource *Resource[T], key any, identifier string) (Result, error) {
	return h.recordHandler.RunWithReadIdentifier(ctx, resource, key, struct{}{}, identifier)
}

type inputHandler[Input, Result any] struct {
	template *Action
	name     string
	call     func(context.Context, Input) (Result, error)
	guard    func(context.Context, ActionRequest[Input]) error
	project  func(Result) map[string]any
}

// InputHandler attaches an operation that takes input but no record.
func (a *Action) InputHandler[Input, Result any](call func(context.Context, Input) (Result, error)) *inputHandler[Input, Result] {
	if call == nil {
		panic("filament: InputHandler takes a callback, not nil")
	}

	return &inputHandler[Input, Result]{template: a.snapshot(), name: functionName(call), call: call}
}

func (h *inputHandler[Input, Result]) Run(ctx context.Context, source ActionSource, input Input) (Result, error) {
	if err := checkAction(ctx, source, h.template); err != nil {
		var zero Result

		return zero, err
	}

	resource, _ := source.(ResourceReader)

	return h.binding(resource).invoke(ctx, nil, "", func(ctx context.Context) (Result, error) {
		return h.call(ctx, input)
	})
}

func pageHandlerResult(result any, err error) (any, error) {
	if receipt, ok := result.(ActionReceipt); ok && receipt.Outcome == "accepted" {
		return actionOutcome{outcome: "accepted", requestID: receipt.ID, workerID: receipt.ID}, err
	}

	return nil, err
}

func (h *inputHandler[Input, Result]) registration(source ActionSource) registeredAction {
	method := NewWriteMethod(func(ctx *Context, input Input) (any, error) {
		return pageHandlerResult(h.Run(ctx.Context, source, input))
	})

	registered := registeredAction{template: h.template, method: method, owner: source, handler: h.name}
	if resource, ok := source.(ResourceReader); ok {
		registered.receipts = h.binding(resource).methods(nil)
	}

	return registered
}

type contextHandler[Result any] struct {
	*inputHandler[struct{}, Result]
}

// ContextHandler attaches an operation that takes only the caller's context.
func (a *Action) ContextHandler[Result any](call func(context.Context) (Result, error)) *contextHandler[Result] {
	if call == nil {
		panic("filament: ContextHandler takes a callback, not nil")
	}

	handler := a.InputHandler(func(ctx context.Context, _ struct{}) (Result, error) {
		return call(ctx)
	})
	handler.name = functionName(call)

	return &contextHandler[Result]{handler}
}

func (h *contextHandler[Result]) Run(ctx context.Context, source ActionSource) (Result, error) {
	return h.inputHandler.Run(ctx, source, struct{}{})
}

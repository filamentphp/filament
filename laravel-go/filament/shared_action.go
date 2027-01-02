package filament

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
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
	template    *Action
	method      Method
	owner       ActionSource
	binding     *recordBinding
	receipts    *receiptMethods
	approvals   *approvalMethods
	processFile func(*Context, []byte) (*fileResult, error)
	// handler names the application function a typed handler runs.
	handler string
}

type recordBinding struct {
	input      reflect.Type
	required   bool
	task       *taskActionBinding
	identifier func(*Context) (string, error)
	locked     func(*Context, *string) (Method, error)
	runAPI     func(ctx context.Context, key string, input map[string]any, identifier *string, approvalID string) (actionAPIResult, error)
	attemptAPI func(ctx context.Context, key string, input map[string]any, identifier *string, requestID, approvalID string) (ActionReceipt, error)
}

// Actions replaces the resource's named actions.
func (r *Resource[T]) Actions(actions ...RegisteredAction) *Resource[T] {
	r.actionRegistry = registerActions(r, actions)
	r.actionDefinitions = slices.Clone(actions)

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
		if registered.template.parentRelationship() != nil && registered.template.resourceAction.definition == nil {
			panic("filament: customize a related record action with Using, not a shared handler")
		}
		name := registered.template.GetKey()
		if strings.TrimSpace(name) == "" || registry[name].template != nil {
			panic("filament: each action needs a unique, non-empty name")
		}
		if registered.template.requiresReadIdentifier && registered.binding == nil && registered.template.bulkHandler == "" {
			panic("filament: RequiresReadIdentifier needs a shared record handler")
		}
		if registered.template.approval != nil && registered.approvals == nil {
			panic(fmt.Sprintf("filament: action %q requires approval, which needs a resource Handler or RecordHandler", name))
		}
		if approval := registered.template.approval; approval != nil && approval.appliedByReviewer && registered.approvals.place == nil {
			panic("filament: AppliedByReviewer needs a shared record handler with input")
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
	if registered.template.bulkHandler != "" && registered.method.call == nil {
		return nil, errors.New("filament: use NewBulkAction to place a bulk-only handler")
	}

	action := registered.placement()
	action.lookup = &actionLookup{source: source, name: name, template: registered.template}

	return action, nil
}

func (registered registeredAction) placement() *Action {
	action := registered.template.snapshot()
	action.api = nil
	action.requiresReadIdentifier = false
	if action.isView() {
		action.isRegistered = registered.isRegistered
	} else if registered.method.call != nil {
		url := action.url
		action.Action(registered.method)
		action.url = url
		action.resourceAction = registered.template.resourceAction
		action.requiresRecordLock = registered.template.requiresRecordLock
		action.isRegistered = registered.isRegistered
		action.recordBinding = registered.binding
		action.receipts = registered.receipts
		if action.receipts != nil && action.receipts.prepareWrite != nil && action.receipts.prepare.call == nil {
			// API writes claim raw attributes. Only create forms claim their own state.
			action.receipts = nil
			action.retryable = false
		}
		action.approvals = registered.approvals
		if action.export != nil && action.export.bulk {
			action.options.set("bulk", true)
		}
		if action.approvals != nil && action.approvals.place != nil {
			action.approvals.place(action)
		}
	}
	if action.save != nil && action.actionSchema == nil {
		action.Schema(action.save.schema())
	}
	if action.create != nil {
		action.create.inherit(action)
	}

	return action
}

func (r registeredAction) isRegistered(ctx *Context) bool {
	if action := r.template.resourceAction; action != nil && action.local {
		return action.definition != nil
	}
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
	if a.isRegistered != nil || a.parentRun != nil {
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
	bulk     func(context.Context, []*T, Input) error
	guard    func(context.Context, *T, ActionRequest[Input]) error
	project  func(Result) map[string]any
}

// Handler attaches a typed operation to a resource action. Run fetches a fresh
// record in the resource scope. The handler must authorize and validate the write.
func (a *Action) Handler[T, Input, Result any](call func(context.Context, *T, Input) (Result, error)) *recordHandler[T, Input, Result] {
	if a.isView() {
		panic("filament: a view action only displays a record")
	}
	if call == nil {
		panic("filament: Handler takes a callback, not nil")
	}

	return &recordHandler[T, Input, Result]{template: a.snapshot(), name: functionName(call), call: call}
}

func (h *recordHandler[T, Input, Result]) Run(ctx context.Context, resource *Resource[T], key any, input Input) (Result, error) {
	return h.run(ctx, resource, key, nil, nil, nil, func(context.Context, *T) (Input, error) { return input, nil })
}

func (h *recordHandler[T, Input, Result]) RunWithReadIdentifier(ctx context.Context, resource *Resource[T], key any, input Input, identifier string) (Result, error) {
	return h.run(ctx, resource, key, &identifier, nil, nil, func(context.Context, *T) (Input, error) { return input, nil })
}

func (b *boundApproval) directRecordRun(ctx context.Context, key any, identifier *string) (*approvedRun, error) {
	target, err := keys.Model(key)
	if err != nil {
		return nil, err
	}

	return b.directRun(ctx, &target, identifier)
}

func (h *recordHandler[T, Input, Result]) run(ctx context.Context, resource *Resource[T], key any, identifier *string, output *actionAPIResult, approved *approvedRun, prepare func(context.Context, *T) (Input, error)) (Result, error) {
	var zero Result
	if h.call == nil {
		return zero, errors.New("filament: use RunBulk with a record selection for this action")
	}
	if err := checkAction(ctx, resource, h.template); err != nil {
		return zero, err
	}
	if h.template.approval != nil && approved == nil {
		var err error
		if approved, err = bindApproval(h.template, resource).directRecordRun(ctx, key, identifier); err != nil {
			return zero, err
		}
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
		if approved != nil {
			if ctx, err = approved.authorize(ctx, &record, input); err != nil {
				return zero, err
			}
		}
		if output != nil {
			output.started = true
		}

		return h.binding(resource).invoke(ctx, key, "", func(ctx context.Context) (Result, error) {
			return h.invoke(ctx, &record, input)
		})
	}
	if approved == nil && output == nil && !check {
		return run(ctx)
	}
	var result Result
	var outcome string
	execute := func(ctx context.Context) error {
		var err error
		result, err = runActionTransaction(ctx, run)
		if err == nil && output != nil {
			outcome, err = output.project(ctx, h.template, result)
		} else {
			outcome = acceptedOutcome(result)
		}

		return err
	}
	var err error
	if approved != nil {
		err = approved.run(ctx, execute, func() string { return outcome })
	} else {
		err = execute(ctx)
	}

	return result, err
}

func (h *recordHandler[T, Input, Result]) registration(source ActionSource) registeredAction {
	resource, ok := source.(*Resource[T])
	if !ok {
		panic(fmt.Sprintf("filament: action %q needs a resource for %v", h.template.GetKey(), reflect.TypeFor[T]()))
	}
	if resource.source != nil {
		panic("filament: a shared model handler cannot run on a source record")
	}
	h.template.checkApprovalInput(reflect.TypeFor[Input]())
	if h.bulk != nil && h.template.approval != nil && h.template.approval.appliedByReviewer {
		panic("filament: a bulk handler can't apply changes as the reviewer")
	}
	if h.call == nil {
		if h.bulk == nil || h.template.api != nil || h.template.retryable {
			panic("filament: register a single-record handler for per-record actions, APIs and retries")
		}
		registered := registeredAction{template: h.template, owner: source}
		if approval := bindApproval(h.template, resource); approval != nil {
			registered.approvals = &approvalMethods{bound: approval}
		}

		return registered
	}
	method := NewWriteMethod(func(ctx *Context, input Input) (any, error) {
		key, err := resource.actionSubjectKey(ctx)
		if err != nil {
			return nil, err
		}

		return pageHandlerResult(h.Run(ctx.Context, resource, key, input))
	})
	approvals := h.approvalMethods(resource)
	binding := &recordBinding{
		input:      reflect.TypeFor[Input](),
		required:   h.template.requiresReadIdentifier,
		task:       h.taskBinding(resource),
		identifier: resource.actionIdentifier,
		locked: func(ctx *Context, identifier *string) (Method, error) {
			if err := checkAction(ctx, resource, h.template); err != nil {
				return Method{}, err
			}
			key, err := resource.actionSubjectKey(ctx)
			if err != nil {
				return Method{}, err
			}
			if approvals != nil {
				approved, err := approvals.bound.directRecordRun(ctx, key, identifier)
				if err != nil {
					return Method{}, err
				}

				return approvals.checked(ctx, approved)
			}
			record, err := resource.findModel(ctx, key, true)
			if err != nil {
				return Method{}, err
			}
			if h.template.requiresReadIdentifier || identifier != nil {
				if err := resource.checkReadIdentifier(ctx, &record, identifier); err != nil {
					return Method{}, err
				}
			}

			return NewWriteMethod(func(ctx *Context, input Input) (any, error) {
				return pageHandlerResult(h.binding(resource).invoke(ctx.Context, key, "", func(ctx context.Context) (Result, error) {
					return h.invoke(ctx, &record, input)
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
		binding.runAPI = func(ctx context.Context, key string, raw map[string]any, identifier *string, approvalID string) (actionAPIResult, error) {
			var output actionAPIResult
			approved, err := h.apiApproval(ctx, resource, key, identifier, approvalID)
			if err != nil {
				return output, err
			}
			if approved != nil {
				identifier = approved.snapshot.ReadIdentifier
			}
			_, err = h.run(ctx, resource, key, identifier, &output, approved, func(ctx context.Context, record *T) (Input, error) {
				return actionInput[T, Input](ctx, record, h.template, raw)
			})

			return output, err
		}
		binding.attemptAPI = func(ctx context.Context, key string, raw map[string]any, identifier *string, id, approvalID string) (ActionReceipt, error) {
			return h.binding(resource).attempt(ctx, key, ActionRequest[Input]{ID: id, APIInput: raw}, identifier, approvalID)
		}
	}

	registered := registeredAction{template: h.template, method: method, owner: source, binding: binding, receipts: h.binding(resource).methods(resource.actionSubjectKey), approvals: approvals, handler: h.name}

	return registered
}

func (r *Resource[T]) actionSubjectKey(ctx *Context) (any, error) {
	return r.recordsForActions().actionSubjectKey(ctx)
}

func (r *modelRecords[T]) actionSubjectKey(ctx *Context) (any, error) {
	subject, err := ctx.Subject[T]()
	if err != nil {
		return nil, err
	}
	var key reflect.Value
	if subject != nil {
		if r.host != nil && r.host.source != nil {
			return r.recordKey(subject)
		}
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
	if h.template.approval != nil {
		approved, err := bindKeylessApproval(h.template, source).directRun(ctx, nil, nil)
		if err == nil {
			ctx, err = approved.authorize(ctx, nil, input)
		}
		if err != nil {
			var zero Result
			return zero, err
		}
	}

	return h.binding(resource).invoke(ctx, nil, "", func(ctx context.Context) (Result, error) {
		return h.invoke(ctx, input)
	})
}

func pageHandlerResult(result any, err error) (any, error) {
	if receipt, ok := result.(ActionReceipt); ok && receipt.Outcome == "accepted" {
		return actionOutcome{outcome: "accepted", requestID: receipt.ID, workerID: receipt.ID}, err
	}

	return nil, err
}

func (h *inputHandler[Input, Result]) registration(source ActionSource) registeredAction {
	h.template.checkApprovalInput(reflect.TypeFor[Input]())
	method := NewWriteMethod(func(ctx *Context, input Input) (any, error) {
		return pageHandlerResult(h.Run(ctx.Context, source, input))
	})

	registered := registeredAction{template: h.template, method: method, owner: source, approvals: h.approvalMethods(source), handler: h.name}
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

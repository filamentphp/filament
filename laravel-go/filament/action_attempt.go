package filament

import (
	"context"
	"encoding/json"
	"errors"
	"maps"
	"net/http"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/web"
)

// ActionRequest supplies typed input for page and direct attempts or raw API input.
// Both are nil on result reads.
type ActionRequest[Input any] struct {
	ID, Key  string
	Input    *Input
	APIInput map[string]any
}

func (h *recordHandler[T, Input, Result]) AuthorizeResultUsing(guard func(context.Context, *T, ActionRequest[Input]) error) *recordHandler[T, Input, Result] {
	h.template.checkReceiptSettings()
	h.guard = guard

	return h
}

func (h *recordHandler[T, Input, Result]) ResultDataUsing(project func(Result) map[string]any) *recordHandler[T, Input, Result] {
	h.template.checkReceiptSettings()
	h.project = project

	return h
}

func (h *recordHandler[T, Input, Result]) Attempt(ctx context.Context, resource *Resource[T], key any, input Input, requestID string) (ActionReceipt, error) {
	return h.binding(resource).attempt(ctx, key, ActionRequest[Input]{ID: requestID, Input: &input}, nil)
}

func (h *recordHandler[T, Input, Result]) AttemptWithReadIdentifier(ctx context.Context, resource *Resource[T], key any, input Input, requestID, identifier string) (ActionReceipt, error) {
	return h.binding(resource).attempt(ctx, key, ActionRequest[Input]{ID: requestID, Input: &input}, &identifier)
}

func (h *recordHandler[T, Input, Result]) Result(ctx context.Context, resource *Resource[T], requestID string) (ActionReceipt, error) {
	return h.binding(resource).result(ctx, requestID)
}

func (h *recordOnlyHandler[T, Result]) AuthorizeResultUsing(guard func(context.Context, *T, ActionRequest[struct{}]) error) *recordOnlyHandler[T, Result] {
	h.recordHandler.AuthorizeResultUsing(guard)

	return h
}

func (h *recordOnlyHandler[T, Result]) ResultDataUsing(project func(Result) map[string]any) *recordOnlyHandler[T, Result] {
	h.recordHandler.ResultDataUsing(project)

	return h
}

func (h *recordOnlyHandler[T, Result]) Attempt(ctx context.Context, resource *Resource[T], key any, requestID string) (ActionReceipt, error) {
	return h.recordHandler.Attempt(ctx, resource, key, struct{}{}, requestID)
}

func (h *recordOnlyHandler[T, Result]) AttemptWithReadIdentifier(ctx context.Context, resource *Resource[T], key any, requestID, identifier string) (ActionReceipt, error) {
	return h.recordHandler.AttemptWithReadIdentifier(ctx, resource, key, struct{}{}, requestID, identifier)
}

func (h *inputHandler[Input, Result]) AuthorizeResultUsing(guard func(context.Context, ActionRequest[Input]) error) *inputHandler[Input, Result] {
	h.template.checkReceiptSettings()
	h.guard = guard

	return h
}

func (h *inputHandler[Input, Result]) ResultDataUsing(project func(Result) map[string]any) *inputHandler[Input, Result] {
	h.template.checkReceiptSettings()
	h.project = project

	return h
}

func (h *inputHandler[Input, Result]) Attempt(ctx context.Context, resource ResourceReader, input Input, requestID string) (ActionReceipt, error) {
	return h.binding(resource).attempt(ctx, nil, ActionRequest[Input]{ID: requestID, Input: &input}, nil)
}

func (h *inputHandler[Input, Result]) Result(ctx context.Context, resource ResourceReader, requestID string) (ActionReceipt, error) {
	return h.binding(resource).result(ctx, requestID)
}

func (h *contextHandler[Result]) AuthorizeResultUsing(guard func(context.Context, ActionRequest[struct{}]) error) *contextHandler[Result] {
	h.inputHandler.AuthorizeResultUsing(guard)

	return h
}

func (h *contextHandler[Result]) ResultDataUsing(project func(Result) map[string]any) *contextHandler[Result] {
	h.inputHandler.ResultDataUsing(project)

	return h
}

func (h *contextHandler[Result]) Attempt(ctx context.Context, resource ResourceReader, requestID string) (ActionReceipt, error) {
	return h.inputHandler.Attempt(ctx, resource, struct{}{}, requestID)
}

type receiptBinding[Input, Result any] struct {
	template *Action
	resource ResourceReader
	guard    func(context.Context, ActionRequest[Input]) (bool, error)
	project  func(Result) map[string]any
	load     func(context.Context, any, ActionRequest[Input], *string) (func(context.Context) (Result, error), error)
}

func (h *recordHandler[T, Input, Result]) binding(resource *Resource[T]) receiptBinding[Input, Result] {
	binding := receiptBinding[Input, Result]{
		template: h.template, resource: resource, project: h.project,
		load: func(ctx context.Context, key any, request ActionRequest[Input], identifier *string) (func(context.Context) (Result, error), error) {
			record, err := resource.actionRecord(ctx, key, h.template, identifier)
			if err != nil {
				return nil, err
			}
			if request.APIInput != nil {
				input, err := actionInput[T, Input](ctx, &record, h.template, request.APIInput)
				if err != nil {
					return nil, err
				}
				request.Input = &input
			}

			return func(ctx context.Context) (Result, error) { return h.call(ctx, &record, *request.Input) }, nil
		},
	}
	if h.guard != nil {
		binding.guard = func(ctx context.Context, request ActionRequest[Input]) (bool, error) {
			record, err := resource.findModel(ctx, request.Key, false)
			if _, missing := errors.AsType[*db.NotFoundError](err); missing {
				return true, h.guard(ctx, nil, request)
			}
			if err != nil {
				return false, err
			}

			return false, h.guard(ctx, &record, request)
		}
	}

	return binding
}

func (h *inputHandler[Input, Result]) binding(resource ResourceReader) receiptBinding[Input, Result] {
	binding := receiptBinding[Input, Result]{
		template: h.template, resource: resource, project: h.project,
		load: func(_ context.Context, _ any, request ActionRequest[Input], _ *string) (func(context.Context) (Result, error), error) {
			return func(ctx context.Context) (Result, error) { return h.call(ctx, *request.Input) }, nil
		},
	}
	if h.guard != nil {
		binding.guard = func(ctx context.Context, request ActionRequest[Input]) (bool, error) {
			return false, h.guard(ctx, request)
		}
	}

	return binding
}

type receiptScope struct {
	Requester, Panel, Tenant string
	RequesterType            string `json:",omitempty"`
	TenantType               string `json:",omitempty"`
}

type receiptIdentity struct {
	Scope            receiptScope
	Resource, Action string
	Target           *string
}

func receiptModelTable(record any) string {
	typeOf := reflect.TypeOf(record).Elem()
	if named, ok := reflect.New(typeOf).Interface().(interface{ TableName() string }); ok {
		return named.TableName()
	}

	return db.TableName(typeOf.Name())
}

func receiptRequester(ctx context.Context, login panelAuthentication) (user any, err error) {
	// `auth.User[U]` panics on a mismatched guard, including a job using
	// `auth.WithUser` with a different principal from the panel's.
	defer func() {
		if recover() != nil {
			err = auth.ErrUnauthenticated
		}
	}()

	return login.currentUser(ctx), nil
}

func (b receiptBinding[Input, Result]) identity(ctx context.Context) (receiptIdentity, error) {
	var identity receiptIdentity
	if b.guard == nil {
		return identity, errors.New("filament: action receipts require explicit result authorization")
	}
	if err := checkAction(ctx, b.resource, b.template); err != nil {
		return identity, err
	}
	if _, err := b.resource.verifiedTenant(ctx); err != nil {
		return identity, err
	}
	scope := receiptScope{Requester: auth.ID(ctx)}
	if strings.TrimSpace(scope.Requester) == "" {
		return identity, auth.ErrUnauthenticated
	}
	var panel *Panel
	memo := memoOf(ctx)
	for memo != nil && memo.owner != nil {
		memo = memoOf(memo.owner)
	}
	if memo != nil {
		panel = memo.panel
	}
	if tenant, _ := ctx.Value(tenantKey{}).(*identifiedTenant); tenant != nil {
		if panel != nil && panel != tenant.panel {
			return identity, auth.DenyAsNotFound()
		}
		panel = tenant.panel
		key, err := keys.Model(tenant.key)
		if err != nil {
			return identity, err
		}
		scope.Tenant = key
		scope.TenantType = receiptModelTable(tenant.record)
	}
	if panel != nil {
		if panels := b.resource.resourcePanels(); len(panels) > 0 && !slices.Contains(panels, panel) {
			return identity, auth.DenyAsNotFound()
		}
		if panel.HasTenancy() && scope.Tenant == "" {
			return identity, auth.DenyAsNotFound()
		}
		scope.Panel = panel.id
		if panel.auth != nil {
			principal, err := receiptRequester(ctx, panel.auth)
			if err != nil {
				return identity, err
			}
			scope.RequesterType = receiptModelTable(principal)
		}
	}

	return receiptIdentity{Scope: scope, Resource: b.resource.resourceSlug(), Action: b.template.GetKey()}, nil
}

func (b receiptBinding[Input, Result]) result(ctx context.Context, id string) (ActionReceipt, error) {
	identity, err := b.identity(ctx)
	if err != nil {
		return ActionReceipt{}, err
	}
	key, err := receiptKey(identity.Scope, id)
	if err != nil {
		return ActionReceipt{}, err
	}
	row, err := lookupReceipt(ctx, key)
	if err != nil {
		return ActionReceipt{}, err
	}

	return b.visibleReceipt(ctx, identity, id, row)
}

func (b receiptBinding[Input, Result]) apiResult(ctx context.Context, id string) (ActionReceipt, error) {
	b.resource = b.resource.apiReader()

	return b.result(ctx, id)
}

// A failed result lookup cannot reject a write that may already have committed.
func receiptReadError(err error) error {
	if _, invalid := errors.AsType[*web.InputError](err); invalid || rejectedStaleRecord(err) {
		return &web.Error{Status: http.StatusInternalServerError, Err: err}
	}

	return err
}

func (b receiptBinding[Input, Result]) visibleReceipt(ctx context.Context, identity receiptIdentity, id string, row storedReceipt) (ActionReceipt, error) {
	var stored receiptIdentity
	if err := json.Unmarshal([]byte(row.Identity), &stored); err != nil {
		return ActionReceipt{}, err
	}
	if stored.Scope != identity.Scope || stored.Action != identity.Action || stored.Resource != identity.Resource {
		return ActionReceipt{}, web.Errorf(http.StatusNotFound, "Not found")
	}
	request := ActionRequest[Input]{ID: id}
	if stored.Target != nil {
		request.Key = *stored.Target
	}
	ctx = db.Writer(ctx)
	missing, err := b.guard(ctx, request)
	if err != nil {
		return ActionReceipt{}, receiptReadError(err)
	}
	receipt := ActionReceipt{ID: id, Outcome: row.Outcome, Data: map[string]any{}}
	if missing || row.Data == nil || *row.Data == "null" {
		return receipt, nil
	}
	decoder := json.NewDecoder(strings.NewReader(*row.Data))
	decoder.UseNumber()
	if err := decoder.Decode(&receipt.Data); err != nil {
		return ActionReceipt{}, err
	}
	if stored.Target != nil && len(receipt.Data) > 0 {
		visible, err := b.resource.Find(ctx, *stored.Target, slices.Collect(maps.Keys(receipt.Data))...)
		if err != nil {
			return ActionReceipt{}, receiptReadError(err)
		}
		maps.DeleteFunc(receipt.Data, func(name string, _ any) bool {
			if visible == nil {
				return true
			}
			_, ok := visible.Attributes[name]

			return !ok
		})
	}

	return receipt, nil
}

type actionAttempt struct {
	id       string
	previous ActionReceipt
	load     func(context.Context) error
	invoke   func(context.Context) error
	result   func() any
	data     func() map[string]any
}

func (b receiptBinding[Input, Result]) prepare(ctx context.Context, target any, request ActionRequest[Input], identifier *string) (*actionAttempt, error) {
	if !b.template.retryable {
		return nil, errors.New("filament: attempts require a retryable resource handler")
	}
	identity, err := b.identity(ctx)
	if err != nil {
		return nil, err
	}
	key, err := receiptKey(identity.Scope, request.ID)
	if err != nil {
		return nil, err
	}
	if target == nil && b.resource.action(b.template.GetKey()).binding != nil {
		return nil, errors.New("filament: a record action requires a key")
	}
	if target != nil {
		request.Key, err = keys.Model(target)
		if err != nil {
			return nil, err
		}
		identity.Target = &request.Key
	}
	missing, err := b.guard(db.Writer(ctx), request)
	if err != nil {
		return nil, err
	}
	row, fresh, err := claimReceipt(ctx, key, identity, []any{request.Input, request.APIInput, identifier}, "unknown", missing)
	if err != nil {
		return nil, err
	}
	if !fresh {
		if missing && (row.Outcome == "unknown" || row.Outcome == "accepted") {
			return nil, web.Errorf(http.StatusNotFound, "Not found")
		}
		previous, err := b.visibleReceipt(ctx, identity, request.ID, row)

		return &actionAttempt{previous: previous}, err
	}
	var result Result
	var invoke func(context.Context) (Result, error)

	return &actionAttempt{
		id: row.ID,
		load: func(ctx context.Context) error {
			var err error
			invoke, err = b.load(ctx, target, request, identifier)

			return err
		},
		invoke: func(ctx context.Context) error {
			var err error
			result, err = b.invoke(ctx, target, row.ID, invoke)

			return err
		},
		result: func() any { return result },
		data: func() map[string]any {
			if b.project == nil || invoke == nil {
				return nil
			}

			return b.project(result)
		},
	}, nil
}

func (a *actionAttempt) finish(ctx context.Context, outcome string) error {
	var data map[string]any
	if outcome != "halt" && outcome != "cancel" {
		data = a.data()
	}
	changed, err := settleReceipt(ctx, a.id, "unknown", outcome, data, "")
	if err == nil && !changed {
		return errors.New("filament: the receipt was already resolved")
	}

	return err
}

func (b receiptBinding[Input, Result]) attempt(ctx context.Context, target any, request ActionRequest[Input], identifier *string) (ActionReceipt, error) {
	viaAPI := request.APIInput != nil
	if viaAPI {
		b.resource = b.resource.apiReader()
	}
	attempt, err := b.prepare(ctx, target, request, identifier)
	if err != nil {
		return ActionReceipt{}, err
	}
	if attempt.previous.Outcome != "" {
		return attempt.previous, nil
	}
	started := false
	run := func(ctx context.Context) (any, error) {
		if err := attempt.load(ctx); err != nil {
			return nil, err
		}
		started = true

		if err := attempt.invoke(context.WithValue(ctx, receiptIDKey{}, attempt.id)); err != nil {
			return nil, err
		}

		return attempt.result(), nil
	}
	if viaAPI || b.template.requiresReadIdentifier || identifier != nil {
		_, err = runActionTransaction(ctx, run)
	} else {
		_, err = run(db.Writer(ctx))
	}
	if err != nil {
		if !started {
			if failure := attempt.finish(ctx, "failure"); failure != nil {
				return ActionReceipt{}, failure
			}
		} else if viaAPI {
			// Even a denial or input error can follow an external effect.
			return ActionReceipt{}, &web.Error{Status: http.StatusInternalServerError, Err: err}
		}

		return ActionReceipt{}, err
	}
	if receipt, ok := attempt.result().(ActionReceipt); ok && receipt.Outcome == "accepted" {
		return b.result(ctx, request.ID)
	}
	outcome := "success"
	if viaAPI && b.template.api.resultUsing != nil {
		here := newContext(ctx, nil)
		here.actionFeedback = &actionOutcome{}
		if _, err := b.template.api.resultUsing(here, attempt.result()); err != nil {
			return ActionReceipt{}, &web.Error{Status: http.StatusInternalServerError, Err: err}
		}
		if here.actionFeedback.outcome != "" {
			outcome = here.actionFeedback.outcome
		}
	}
	if outcome != "unknown" {
		if err := attempt.finish(ctx, outcome); err != nil {
			return ActionReceipt{}, err
		}
	}

	return b.result(ctx, request.ID)
}

type receiptMethods struct {
	prepare, result Method
	read            func(context.Context, string) (ActionReceipt, error)
}

func (b receiptBinding[Input, Result]) methods(target func(*Context) (any, error)) *receiptMethods {
	if b.guard == nil {
		return nil
	}

	return &receiptMethods{
		read: b.apiResult,
		prepare: NewMethod(func(ctx *Context, input Input) (*actionAttempt, error) {
			id, _ := ctx.mount["requestId"].(string)
			var key any
			if target != nil {
				var err error
				key, err = target(ctx)
				if err != nil {
					return nil, err
				}
			}

			var identifier *string
			if value, supplied := ctx.mount["readIdentifier"]; supplied && target != nil {
				text, _ := value.(string)
				identifier = &text
			}

			return b.prepare(ctx.Context, key, ActionRequest[Input]{ID: id, Input: &input}, identifier)
		}),
		result: NewMethod(func(ctx *Context, args struct {
			RequestID string `json:"requestId"`
		},
		) (ActionReceipt, error) {
			return b.result(ctx.Context, args.RequestID)
		}),
	}
}

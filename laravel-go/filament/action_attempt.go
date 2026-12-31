package filament

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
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
	return h.binding(resource).attempt(ctx, key, ActionRequest[Input]{ID: requestID, Input: &input}, nil, "")
}

func (h *recordHandler[T, Input, Result]) AttemptWithReadIdentifier(ctx context.Context, resource *Resource[T], key any, input Input, requestID, identifier string) (ActionReceipt, error) {
	return h.binding(resource).attempt(ctx, key, ActionRequest[Input]{ID: requestID, Input: &input}, &identifier, "")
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
	return h.binding(resource).attempt(ctx, nil, ActionRequest[Input]{ID: requestID, Input: &input}, nil, "")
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
	template    *Action
	resource    ResourceReader
	mounted     *Context
	row         *recordActionTarget
	guard       func(context.Context, ActionRequest[Input]) (bool, error)
	project     func(Result) map[string]any
	mapAPI      func(context.Context, any, map[string]any) (Input, error)
	load        func(context.Context, any, ActionRequest[Input], *string, *approvedRun) (func(context.Context) (Result, error), error)
	approval    *boundApproval
	checkLocked bool
}

func (h *recordHandler[T, Input, Result]) binding(resource *Resource[T]) receiptBinding[Input, Result] {
	return h.checkedBinding(resource, nil)
}

func (h *recordHandler[T, Input, Result]) checkedBinding(resource *Resource[T], check func(context.Context, *T, Input) (func(context.Context) context.Context, error)) receiptBinding[Input, Result] {
	binding := receiptBinding[Input, Result]{
		template: h.template, resource: resource, project: h.project, approval: bindApproval(h.template, resource),
		mapAPI: func(ctx context.Context, record any, raw map[string]any) (Input, error) {
			return actionInput[T, Input](ctx, record.(*T), h.template, cloneValue(raw).(map[string]any))
		},
		checkLocked: check != nil,
		load: func(ctx context.Context, key any, request ActionRequest[Input], identifier *string, approved *approvedRun) (func(context.Context) (Result, error), error) {
			template := h.template
			if check != nil {
				template = new(*template)
				template.requiresRecordLock = true
			}
			record, err := resource.actionRecord(ctx, key, template, identifier)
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
			var asRequester func(context.Context) context.Context
			if check != nil {
				asRequester, err = check(ctx, &record, *request.Input)
				if err != nil {
					return nil, err
				}
				ctx = asRequester(ctx)
			}
			if approved != nil {
				if _, err := approved.authorize(ctx, &record, *request.Input); err != nil {
					return nil, err
				}
			}

			return func(ctx context.Context) (Result, error) {
				// Rebind only the requester: the invocation adds receipt and acceptance metadata.
				if asRequester != nil {
					ctx = asRequester(ctx)
				}
				if approved != nil {
					ctx = approved.mark(ctx)
				}

				return h.invoke(ctx, &record, *request.Input)
			}, nil
		},
	}
	if h.guard != nil {
		binding.guard = recordReceiptGuard(resource, h.guard)
	}

	return binding
}

func recordReceiptGuard[T, Input any](resource *Resource[T], guard func(context.Context, *T, ActionRequest[Input]) error) func(context.Context, ActionRequest[Input]) (bool, error) {
	return func(ctx context.Context, request ActionRequest[Input]) (bool, error) {
		record, err := resource.findModel(ctx, request.Key, false)
		if _, missing := errors.AsType[*db.NotFoundError](err); missing {
			return true, guard(ctx, nil, request)
		}
		if err != nil {
			return false, err
		}

		return false, guard(ctx, &record, request)
	}
}

func (h *inputHandler[Input, Result]) binding(resource ResourceReader) receiptBinding[Input, Result] {
	binding := receiptBinding[Input, Result]{
		template: h.template, resource: resource, project: h.project, approval: bindKeylessApproval(h.template, resource),
		load: func(ctx context.Context, _ any, request ActionRequest[Input], _ *string, approved *approvedRun) (func(context.Context) (Result, error), error) {
			if approved == nil {
				return func(ctx context.Context) (Result, error) { return h.invoke(ctx, *request.Input) }, nil
			}
			if _, err := approved.authorize(ctx, nil, *request.Input); err != nil {
				return nil, err
			}

			return func(ctx context.Context) (Result, error) { return h.invoke(approved.mark(ctx), *request.Input) }, nil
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
	Parent                   string `json:",omitempty"`
	// Parents holds a nested resource's parent route keys, sorted by parameter.
	Parents string `json:",omitempty"`
}

type receiptIdentity struct {
	Scope            receiptScope
	Resource, Action string
	Page             string `json:",omitempty"`
	Target           *string
	Approval         string `json:",omitempty"`
	Mount            string `json:",omitempty"`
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
	if b.guard == nil {
		return receiptIdentity{}, errors.New("filament: action receipts require explicit result authorization")
	}
	if b.mounted != nil && b.template.resourceAction != nil && b.template.resourceAction.file != nil {
		return b.template.resourceAction.file.identity(b.mounted)
	}

	return registeredReceiptIdentity(ctx, b.resource, b.template)
}

func registeredReceiptIdentity(ctx context.Context, resource ResourceReader, template *Action) (receiptIdentity, error) {
	if resource == nil {
		return receiptIdentity{}, auth.DenyAsNotFound()
	}
	if err := checkAction(ctx, resource, template); err != nil {
		return receiptIdentity{}, err
	}

	return actionReceiptIdentity(ctx, resource, template)
}

func actionReceiptIdentity(ctx context.Context, resource ResourceReader, template *Action) (receiptIdentity, error) {
	var identity receiptIdentity
	if resource != nil {
		if _, err := resource.verifiedTenant(ctx); err != nil {
			return identity, err
		}
		identity.Resource = resource.resourceSlug()
	}
	scope := receiptScope{Requester: auth.ID(ctx)}
	if parent := template.parentRelationship(); parent != nil {
		var err error
		scope.Parent, err = parent.identity(ctx)
		if err != nil {
			return identity, err
		}
	}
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
	if resource == nil {
		if panel == nil || panel.auth == nil || memo == nil || memo.page == nil {
			return identity, auth.DenyAsNotFound()
		}
		identity.Page = memo.page.slug
	}
	if panel != nil {
		if resource != nil {
			if panels := resource.resourcePanels(); len(panels) > 0 && !slices.Contains(panels, panel) {
				return identity, auth.DenyAsNotFound()
			}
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

	if resource != nil && resource.parentRegistration() != nil {
		// A request under one parent never replays a result recorded under another.
		parents, err := parentRouteKeys(ctx, resource)
		if err != nil {
			return identity, err
		}
		if len(parents) > 0 {
			scope.Parents = fmt.Sprint(parents)
		}
	}
	identity.Scope, identity.Action = scope, template.GetKey()

	return identity, nil
}

func (b receiptBinding[Input, Result]) result(ctx context.Context, id string) (ActionReceipt, error) {
	identity, err := b.identity(ctx)
	if err != nil {
		return ActionReceipt{}, err
	}
	key, err := receiptKey(ctx, identity.Scope, id)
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
	if stored.Scope != identity.Scope || stored.Action != identity.Action || stored.Resource != identity.Resource || stored.Page != identity.Page || stored.Mount != identity.Mount {
		return ActionReceipt{}, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	if b.row != nil && (stored.Target == nil || *stored.Target != b.row.key) {
		return ActionReceipt{}, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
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
	if b.row != nil && b.row.missing && !missing {
		// A surviving record outside the selected page cannot use deletion recovery.
		return ActionReceipt{}, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	if b.approval != nil {
		// The result stays tied to the approval that authorized it, under current permissions.
		if err := b.approval.recheck(ctx, stored.Approval, request.Key); err != nil {
			return ActionReceipt{}, err
		}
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
	approved *approvedRun
	load     func(context.Context) error
	invoke   func(context.Context) error
	result   func() any
	data     func() map[string]any
}

func (b receiptBinding[Input, Result]) prepare(ctx context.Context, target any, request ActionRequest[Input], identifier *string, approvalID string) (*actionAttempt, error) {
	if !b.template.retryable {
		return nil, errors.New("filament: attempts require a retryable resource handler")
	}
	identity, err := b.identity(ctx)
	if err != nil {
		return nil, err
	}
	key, err := receiptKey(ctx, identity.Scope, request.ID)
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
	var approved *approvedRun
	var record any
	switch {
	case b.approval == nil && approvalID != "":
		return nil, errApprovalNotRequired(ctx)
	case b.approval != nil && approvalID == "":
		if approved, err = b.approval.directRun(ctx, identity.Target, identifier); err != nil {
			return nil, err
		}
		if record, err = approved.precheck(ctx); err != nil {
			return nil, err
		}
	case b.approval != nil:
		// A refused approval claims nothing, so a corrected request may reuse the ID.
		var input any
		if request.APIInput == nil {
			input = *request.Input
		}
		if approved, err = b.approval.prepareTarget(ctx, approvalID, identity.Target, input, identifier); err != nil {
			return nil, err
		}
		if record, err = approved.precheck(ctx); err != nil {
			return nil, err
		}
		// A used approval can only replay the attempt that used it, so a new request ID stores nothing.
		round, err := b.approval.rounds.get(ctx, approvalID, false)
		if err != nil {
			return nil, err
		}
		if round.Outcome != nil {
			if _, err := lookupReceipt(ctx, key); db.IsNotFound(err) {
				return nil, errApprovalUnavailable(ctx)
			} else if err != nil {
				return nil, err
			}
		}
		identity.Approval = approvalID
		identifier = approved.snapshot.ReadIdentifier
	}
	fingerprint := []any{request.Input, request.APIInput, identifier}
	if approved != nil && b.approval.definition.requiredWhen.call != nil {
		input := request.Input
		if request.APIInput != nil {
			// The same wire input may map to different handler data on a retry.
			mapped, err := b.mapAPI(ctx, record, request.APIInput)
			if err != nil {
				return nil, err
			}
			input = &mapped
			approved.snapshot.Input, err = approvalInput(ctx, mapped)
			if err != nil {
				return nil, err
			}
			fingerprint = append(fingerprint, approved.snapshot.Input)
			if !approved.direct {
				if err := b.approval.checkRound(ctx, approvalID, &approved.snapshot, false, record); err != nil {
					return nil, err
				}
			}
		}
		if approved.direct {
			if err := b.approval.checkInput(ctx, record, *input); err != nil {
				return nil, err
			}
		}
	}
	row, fresh, err := claimReceipt(ctx, key, identity, fingerprint, "unknown", missing)
	if err != nil {
		return nil, err
	}
	if !fresh {
		if missing && (row.Outcome == "unknown" || row.Outcome == "accepted") {
			return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
		}
		previous, err := b.visibleReceipt(ctx, identity, request.ID, row)

		return &actionAttempt{previous: previous}, err
	}
	var result Result
	var invoke func(context.Context) (Result, error)

	return &actionAttempt{
		id:       row.ID,
		approved: approved,
		load: func(ctx context.Context) error {
			var err error
			invoke, err = b.load(ctx, target, request, identifier, approved)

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
	if a.data != nil && outcome != "halt" && outcome != "cancel" {
		data = a.data()
	}
	changed, err := settleReceipt(ctx, a.id, "unknown", outcome, data, "")
	if err == nil && !changed {
		return errors.New("filament: the receipt was already resolved")
	}

	return err
}

func (b receiptBinding[Input, Result]) attempt(ctx context.Context, target any, request ActionRequest[Input], identifier *string, approvalID string) (ActionReceipt, error) {
	viaAPI := request.APIInput != nil
	if viaAPI {
		b.resource = b.resource.apiReader()
	}
	attempt, err := b.prepare(ctx, target, request, identifier, approvalID)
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
	outcome := "success"
	execute := func(ctx context.Context) error {
		result, err := runActionTransaction(ctx, run)
		if err == nil && viaAPI {
			var output actionAPIResult
			outcome, err = output.project(ctx, b.template, result)
		} else if acceptedOutcome(result) != "" {
			outcome = "accepted"
		}

		return err
	}
	switch {
	case attempt.approved != nil:
		err = attempt.approved.run(ctx, execute, func() string { return outcome })
	case viaAPI || b.checkLocked || b.template.requiresReadIdentifier || identifier != nil:
		err = execute(ctx)
	default:
		_, err = run(db.Writer(ctx))
	}
	if err != nil {
		if !started {
			if failure := attempt.finish(ctx, "failure"); failure != nil {
				return ActionReceipt{}, failure
			}
		} else if viaAPI || b.checkLocked {
			// Even a denial or input error can follow an external effect.
			return ActionReceipt{}, &web.Error{Status: http.StatusInternalServerError, Err: err}
		}

		return ActionReceipt{}, err
	}
	if receipt, ok := attempt.result().(ActionReceipt); ok && receipt.Outcome == "accepted" {
		return b.result(ctx, request.ID)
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
	prepareWrite    func(context.Context, any, ActionRequest[map[string]any], *string, string) (*actionAttempt, error)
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
			approvalID, _ := ctx.mount["approvalId"].(string)

			return b.prepare(ctx.Context, key, ActionRequest[Input]{ID: id, Input: &input}, identifier, approvalID)
		}),
		result: NewMethod(func(ctx *Context, args struct {
			RequestID string `json:"requestId"`
		},
		) (ActionReceipt, error) {
			binding := b
			binding.row = ctx.recordAction
			binding.mounted = ctx

			return binding.result(ctx.Context, args.RequestID)
		}),
	}
}

package filament

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/rate"
	"go.laravel.com/web"
)

var (
	// ErrHalt rolls back the action and leaves its editor open.
	ErrHalt = errors.New("filament: action halted")
	// ErrCancel rolls back the action and dismisses its editor.
	ErrCancel = errors.New("filament: action cancelled")
)

type actionHalt string

func (h actionHalt) Error() string { return string(h) }
func (h actionHalt) Unwrap() error { return ErrHalt }

// Halt rolls back the action and keeps its editor open with a user-facing message.
func Halt(message string) error { return actionHalt(message) }

// AuthorizeUsing hides denied actions and checks access again on requests.
func (a *ActionBase[Self]) AuthorizeUsing(authorize func(ctx *Context) error) Self {
	a.authorize = authorize
	return a.self
}

// RateLimit sets per-user limits, by IP for guests. Call without arguments to clear.
func (a *ActionBase[Self]) RateLimit(limits ...rate.Limit) Self {
	a.limits = slices.Clone(limits)
	return a.self
}

// DatabaseTransaction wraps both hooks and the action handler in one transaction.
func (a *ActionBase[Self]) DatabaseTransaction(enabled bool) Self {
	a.transaction = enabled
	return a.self
}

// ValidateParentForm checks the surrounding draft without submitting it.
func (a *ActionBase[Self]) ValidateParentForm(validate bool) Self {
	a.validateParent = validate
	return a.self
}

// AccessTableFilters makes validated filters available to a header or toolbar action.
func (a *ActionBase[Self]) AccessTableFilters[V bool | func(*Context) (bool, error)](condition V) Self {
	a.accessTableFilters = NewProp[bool](condition)

	return a.self
}

// Before runs after validation and before the action handler.
func (a *ActionBase[Self]) Before(before func(ctx *Context) error) Self {
	a.before = before
	return a.self
}

// After runs when the handler returns a nil error, even if it reports a failure.
func (a *ActionBase[Self]) After(after func(ctx *Context) error) Self {
	a.after = after
	return a.self
}

type actionOutcome struct {
	outcome   string
	requestID string
	workerID  string
	message   string
	errors    *submissionErrors
}

type actionReplacement struct {
	Action    string         `json:"action"`
	Arguments map[string]any `json:"arguments,omitempty"`
}

type actionResult struct {
	result      any
	replacement *actionReplacement
}

// Surface keys are local. Include their owners, but never let a different
// repeater item key give the same action a fresh allowance.
func actionRateLimitPath(ctx *Context) []string {
	memo := memoOf(ctx)
	key := memo.method.Component
	resolved := ctx.where.tree
	for index := resolved.indexOf(key); index >= 0; index = resolved.entries[index].parent {
		entry := &resolved.entries[index]
		if entry.item != "" {
			end := len(entry.key)
			key = key[:end-len(entry.item)] + "*" + key[end:]
		}
	}
	if memo.owner == nil {
		return []string{key}
	}
	surface, _ := memoOf(memo.owner).method.Arguments["surface"].(string)

	return append(actionRateLimitPath(memo.owner), surface, key)
}

func (a *ActionBase[Self]) checkExecution(ctx *Context) error {
	if a.isRegistered != nil && !a.isRegistered(ctx) {
		return web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	// A delayed submission from an older page must never fall back to Run.
	if _, requested := ctx.mount["requestId"]; requested && a.isRegistered != nil && !a.retryable {
		return web.Errorf(http.StatusConflict, "%s", localization.Get(ctx, "filament-actions::action.errors.retries_unavailable"))
	}
	if _, approving := ctx.mount["approvalId"]; approving && a.approvals == nil {
		return errApprovalNotRequired(ctx)
	}
	access, err := a.accessTableFilters.Resolve(ctx)
	if err != nil {
		return err
	}
	if access {
		ctx.tableFilters, err = resolveTableFilters(ctx)
		if err != nil {
			return err
		}
	}
	if len(a.limits) > 0 {
		request := ctx.Request()
		identity := "ip:" + request.IPNetwork()
		if user := auth.ID(request); user != "" {
			identity = "user:" + user
		}
		key := fmt.Sprintf("filament:%q:%q:%q", request.URL.Path, actionRateLimitPath(ctx), identity)
		if _, err := rate.Attempt(ctx, key, a.limits[0], a.limits[1:]...); err != nil {
			return err
		}
	}

	return nil
}

func (a *ActionBase[Self]) execute(ctx *Context, arguments map[string]any) (any, error) {
	if err := a.checkExecution(ctx); err != nil {
		return nil, err
	}
	approvalID, approving := ctx.mount["approvalId"]
	if a.approval != nil && a.approvals == nil {
		return nil, errors.New("filament: RequiresApproval needs a handler registered on a resource or panel")
	}
	var approved *approvedRun
	if a.approvals != nil {
		if id, ok := approvalID.(string); approving && (!ok || id == "") {
			return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-actions::approval.validation.invalid_id"))
		}
		if !approving && a.approval.authorizeDirectRun.call != nil {
			prepared, err := a.approvals.prepare.call(ctx, arguments)
			if err == nil {
				approved = prepared.(*approvedRun)
			} else if _, denied := errors.AsType[*auth.Denial](err); !denied {
				return nil, err
			}
		}
		if !approving && approved == nil {
			if _, err := a.approvals.request.call(ctx, arguments); err != nil {
				return nil, err
			}
			if err := NewNotification().ID("filament:approval-requested").Title(localization.Get(ctx, "filament-actions::approval.notifications.requested.title")).Success().Send(ctx.Request()); err != nil {
				return nil, err
			}
			// The action hasn't run, so close the modal without its success feedback or redirect.
			return actionOutcome{outcome: "cancel"}, nil
		}
		if !a.retryable && approved == nil {
			prepared, err := a.approvals.prepare.call(ctx, arguments)
			if err != nil {
				return nil, err
			}
			approved = prepared.(*approvedRun)
		}
	}
	attempt, err := a.prepareAttempt(ctx, arguments)
	if err != nil {
		return nil, err
	}
	if attempt != nil {
		if attempt.previous.Outcome != "" {
			return attempt.replay(ctx), nil
		}
		approved = attempt.approved
		if approved != nil {
			if err := approved.reserve(ctx); err != nil {
				return nil, errors.Join(err, attempt.finish(ctx, "failure"))
			}
		}
		markActionUncertain(ctx)
	}

	return a.executePrepared(ctx, arguments, attempt, approved)
}

func (a *ActionBase[Self]) prepareAttempt(ctx *Context, arguments map[string]any) (*actionAttempt, error) {
	if !a.retryable {
		return nil, nil
	}
	if a.receipts == nil {
		return nil, auth.DenyAsNotFound()
	}
	prepared, err := a.receipts.prepare.call(ctx, arguments)
	if err != nil {
		return nil, err
	}

	return prepared.(*actionAttempt), nil
}

func (a *actionAttempt) replay(ctx context.Context) any {
	switch a.previous.Outcome {
	case "success":
		return nil
	case "accepted":
		return actionOutcome{outcome: "accepted", requestID: a.previous.ID}
	case "halt", "cancel":
		return actionOutcome{outcome: a.previous.Outcome}
	case "failure":
		return actionOutcome{outcome: "failure", message: localization.Get(ctx, "filament-actions::action.errors.failure")}
	case "partialSuccess":
		return actionOutcome{outcome: "partialSuccess", message: localization.Get(ctx, "filament-actions::action.errors.partial_success")}
	default:
		return actionOutcome{outcome: "unknown", message: localization.Get(ctx, "filament-actions::action.errors.unknown")}
	}
}

func (a *ActionBase[Self]) executePrepared(ctx *Context, arguments map[string]any, attempt *actionAttempt, approved *approvedRun) (any, error) {
	identifier, supplied := ctx.mount["readIdentifier"]
	check := a.recordBinding != nil && (a.recordBinding.required || supplied)
	stoppedBeforeHandler := false
	stale := false
	run := func(transaction context.Context) (any, error) {
		here := *ctx
		here.Context = transaction
		if attempt != nil {
			here.Context = context.WithValue(transaction, receiptIDKey{}, attempt.id)
		}
		here.actionReplacement = nil
		here.actionFeedback = &actionOutcome{}
		handler := a.handler
		if attempt != nil && attempt.load != nil {
			if err := attempt.load(here.Context); err != nil {
				stale = rejectedStaleRecord(err)
				return nil, err
			}
			handler.call = func(ctx *Context, _ map[string]any) (any, error) {
				return nil, attempt.invoke(ctx.Context)
			}
		} else if approved != nil {
			var err error
			handler, err = a.approvals.checked(&here, approved)
			if err != nil {
				stale = rejectedStaleRecord(err)
				return nil, err
			}
		} else if a.resourceAction != nil {
			var read *string
			if supplied {
				value, _ := identifier.(string)
				read = &value
			}
			if err := a.resourceAction.prepare(&here, nil, read); err != nil {
				return nil, err
			}
		} else if check {
			value, _ := identifier.(string)
			var err error
			handler, err = a.recordBinding.locked(&here, &value)
			if err != nil {
				return nil, err
			}
		}

		if attempt != nil {
			stoppedBeforeHandler = true
			call := handler.call
			handler.call = func(ctx *Context, arguments map[string]any) (any, error) {
				stoppedBeforeHandler = false
				return call(ctx, arguments)
			}
		}
		result, err := a.process(&here, handler, arguments)
		if _, unconfirmed := errors.AsType[unconfirmedSourceWrite](err); unconfirmed {
			ctx.Request().Report(web.Errorf(http.StatusInternalServerError, "filament: could not confirm the action outcome: %w", err))

			return markActionUncertain(ctx), nil
		}
		if err == nil && attempt != nil && attempt.result != nil {
			if receipt, ok := attempt.result().(ActionReceipt); ok && receipt.Outcome == "accepted" {
				requestID, _ := ctx.mount["requestId"].(string)
				result = actionOutcome{outcome: "accepted", requestID: requestID, workerID: receipt.ID}
			}
		}
		if err != nil {
			return nil, err
		}

		if feedback, ok := result.(actionOutcome); ok && feedback.outcome == "accepted" {
			return feedback, nil
		}
		if here.actionFeedback.outcome != "" {
			return *here.actionFeedback, nil
		}
		if a.handler.writes && a.actionSchema == nil {
			// A later form hook or render can fail after this write is permanent.
			markActionUncertain(ctx)
		}
		if here.actionReplacement != nil {
			return actionResult{result: result, replacement: here.actionReplacement}, nil
		}

		return result, nil
	}

	var result any
	var err error
	if approved != nil && attempt == nil {
		if err := approved.reserve(ctx); err != nil {
			return nil, err
		}
	}
	if a.resourceAction != nil && a.resourceAction.source != nil {
		result, err = run(ctx.Context)
	} else if a.transaction || check || a.requiresRecordLock || approved != nil {
		result, err = runActionTransaction(ctx, run)
		_, committed := errors.AsType[*db.AfterCommitError](err)
		if err != nil && !committed && ctx.saveFormComponent != nil {
			// An After hook can roll back a component save and its upload moves.
			request, _ := memoOf(ctx).method.innermost()
			request.saved = false
		}
		if (err == nil || committed) && attempt != nil && a.create != nil {
			// A failed commit callback or receipt settlement cannot undo the insert or its moved uploads.
			request, _ := memoOf(ctx).method.innermost()
			request.saved = true
		}
	} else {
		result, err = run(ctx.Context)
	}
	if approved != nil {
		feedback, _ := result.(actionOutcome)
		if settled := approved.finish(ctx, feedback.outcome, err); settled != nil {
			err = errors.Join(err, settled)
		}
		// Nothing ran when the round refused the attempt, so the request ID can't have an effect.
		if attempt != nil && !approved.started && err != nil {
			if errors.Is(err, errApprovalConflict) && !uncertainActionError(err) {
				if err := attempt.finish(ctx, "failure"); err != nil {
					return markActionUncertain(ctx), nil
				}

				return actionOutcome{outcome: "failure", message: err.Error()}, nil
			}
			request, _ := memoOf(ctx).method.innermost()
			request.terminal = nil

			return nil, errors.Join(err, attempt.finish(ctx, "failure"))
		}
	}
	if rejectedStaleRecord(err) && (attempt == nil || stale) {
		if attempt != nil {
			if err := attempt.finish(ctx, "failure"); err != nil {
				return markActionUncertain(ctx), nil
			}
		}

		return actionOutcome{outcome: "failure", message: localization.Get(ctx, "filament-actions::action.errors.stale_record")}, nil
	}
	if err != nil && a.resourceAction != nil && !uncertainActionError(err) {
		if db.IsNotFound(err) {
			key := "filament-actions::action.errors.record_unavailable"
			if a.resourceAction.ability == abilityEdit {
				key = "filament-actions::edit.single.unavailable"
			}

			result, err = actionOutcome{outcome: "failure", message: localization.Get(ctx, key)}, nil
		}
		if errors.Is(err, ErrActionFailed) {
			result, err = actionOutcome{outcome: "failure", message: localization.Get(ctx, a.resourceAction.failure)}, nil
		}
	}
	if err != nil && attempt == nil {
		return resolveActionOutcome(nil, err)
	}
	// Even an explicit stop from the handler or After may follow an external effect.
	if err != nil && stoppedBeforeHandler {
		result, err = resolveActionOutcome(nil, err)
	}

	feedback, reported := result.(actionOutcome)
	finishing := false
	if attempt != nil && err == nil && feedback.outcome != "unknown" && feedback.outcome != "accepted" {
		outcome := "success"
		if reported {
			outcome = feedback.outcome
		}
		finishing = true
		err = attempt.finish(ctx, outcome)
	}
	if err != nil {
		// In debug mode, an unexpected error from the action surfaces instead, and the receipt stays unknown.
		if !finishing && config.From(ctx).App.Debug && web.StatusOf(err) >= http.StatusInternalServerError && !errors.Is(err, ErrHalt) && !errors.Is(err, ErrCancel) && !errors.Is(err, ErrActionFailed) {
			return nil, err
		}
		// A correctable form error would let the browser submit a new request ID.
		ctx.Request().Report(web.Errorf(http.StatusInternalServerError, "filament: could not confirm the action outcome: %w", err))

		return markActionUncertain(ctx), nil
	}
	if !reported || feedback.outcome == "failure" {
		return result, nil
	}
	// Releasing a savepoint doesn't commit the enclosing transaction.
	if db.InTransaction(ctx) {
		feedback = actionOutcome{outcome: "unknown", requestID: feedback.requestID, message: localization.Get(ctx, "filament-actions::action.errors.uncommitted")}
	}
	request, _ := memoOf(ctx).method.innermost()
	request.terminal = &feedback

	return feedback, nil
}

func (a *ActionBase[Self]) process(ctx *Context, handler Method, arguments map[string]any) (any, error) {
	result, err := a.callWithHooks(ctx, handler, arguments)
	if a.resourceAction != nil && !errors.Is(err, ErrActionFailed) && !uncertainActionError(err) {
		if _, query := errors.AsType[*db.QueryError](err); query && !db.IsNotFound(err) && !surfacesWriteErrors(ctx) {
			err = failWrite(ctx, err)
		}
	}

	return result, err
}

func (a *ActionBase[Self]) callWithHooks(ctx *Context, handler Method, arguments map[string]any) (any, error) {
	if a.before != nil {
		var key any
		if a.resourceAction != nil && a.resourceAction.parent != nil && a.requiresRecordLock {
			key = a.resourceAction.parent.childKey(ctx.subjectInstance())
		}
		if err := a.before(ctx); err != nil {
			return nil, err
		}
		if a.resourceAction != nil && a.resourceAction.parent != nil {
			parent := a.resourceAction.parent
			owner, err := parent.resolve(ctx, true)
			if err != nil {
				return nil, err
			}
			parent.bindScope(ctx, owner)
			if key != nil {
				if !sameSelector(key, parent.childKey(ctx.subjectInstance())) {
					return nil, auth.DenyAsNotFound()
				}
				if err := parent.member(ctx, parent.local(owner), key, true); err != nil {
					return nil, err
				}
				if err := parent.reauthorize(ctx, key); err != nil {
					return nil, err
				}
			}
		}
	}
	result, err := handler.call(ctx, arguments)
	if a.resourceAction != nil && a.resourceAction.isWriteRefusal(err) {
		return nil, failWrite(ctx, err)
	}
	if err != nil {
		return nil, err
	}
	if a.after != nil {
		if err := a.after(ctx); err != nil {
			if a.resourceAction != nil && a.resourceAction.source != nil {
				return nil, unconfirmedSourceWrite{err}
			}

			return nil, err
		}
	}
	if check, ok := result.(checkRelationshipOwnership); ok {
		return nil, check()
	}

	return result, nil
}

func markActionUncertain(ctx *Context) actionOutcome {
	request, _ := memoOf(ctx).method.innermost()
	request.terminal = &actionOutcome{outcome: "unknown", message: localization.Get(ctx, "filament-actions::action.errors.unknown")}

	return *request.terminal
}

// TransactionValue reports after-commit failures but returns success. Commit
// returns the failure so the action can't confirm work that didn't finish.
func runActionTransaction[R any](ctx context.Context, run func(context.Context) (R, error)) (result R, err error) {
	var zero R
	transaction, err := db.From(ctx).Begin(ctx)
	if err != nil {
		return zero, err
	}
	// Rollback is a no-op after commit and also runs on panic.
	defer func() {
		if rollbackErr := transaction.Rollback(ctx); rollbackErr != nil {
			err = errors.Join(err, rollbackErr)
		}
	}()

	result, err = run(transaction.Context(ctx))
	if err != nil {
		return result, err
	}
	if err := transaction.Commit(ctx); err != nil {
		// A queue push can fail after the receipt commits. Never overwrite a
		// worker that already reported a result before a later callback failed.
		var workerID string
		switch value := any(result).(type) {
		case ActionReceipt:
			if value.Outcome == "accepted" {
				workerID = value.ID
			}
		case actionOutcome:
			workerID = value.workerID
		}
		if workerID != "" {
			if _, failure := MarkActionReceiptUnknown(ctx, workerID); failure != nil {
				err = errors.Join(err, failure)
			}
		}
		if here, ok := ctx.(*Context); ok && memoOf(here) != nil && memoOf(here).method != nil {
			markActionUncertain(here)
		}

		return zero, &web.Error{Status: http.StatusInternalServerError, Err: err}
	}

	return result, nil
}

func uncertainActionError(err error) bool {
	// A rollback failure is joined to the callback error. A join of
	// ordinary client errors alone still carries the application's status.
	group, joined := errors.AsType[interface {
		error
		Unwrap() []error
	}](err)
	_, afterCommit := errors.AsType[*db.AfterCommitError](err)

	return afterCommit || (joined && len(group.Unwrap()) > 1 && slices.ContainsFunc(group.Unwrap(), func(cause error) bool {
		return web.StatusOf(cause) >= http.StatusInternalServerError
	}))
}

func resolveActionOutcome(result any, err error) (any, error) {
	if uncertainActionError(err) {
		return nil, &web.Error{Status: http.StatusInternalServerError, Err: err}
	}

	switch {
	case errors.Is(err, ErrHalt):
		message, _ := errors.AsType[actionHalt](err)
		return actionOutcome{outcome: "halt", message: string(message)}, nil
	case errors.Is(err, ErrCancel):
		return actionOutcome{outcome: "cancel"}, nil
	}

	return result, err
}

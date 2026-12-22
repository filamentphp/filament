package filament

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"slices"

	"go.laravel.com/auth"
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
	outcome string
	message string
	errors  *submissionErrors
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

func (a *ActionBase[Self]) execute(ctx *Context, arguments map[string]any) (any, error) {
	if a.isRegistered != nil && !a.isRegistered(ctx) {
		return nil, web.Errorf(http.StatusNotFound, "Not found")
	}
	if len(a.limits) > 0 {
		request := ctx.Request()
		identity := "ip:" + request.IP()
		if user := auth.ID(request); user != "" {
			identity = "user:" + user
		}
		key := fmt.Sprintf("filament:%q:%q:%q", request.URL.Path, actionRateLimitPath(ctx), identity)
		if _, err := rate.Attempt(ctx, key, a.limits[0], a.limits[1:]...); err != nil {
			return nil, err
		}
	}

	identifier, supplied := ctx.mount["readIdentifier"]
	check := a.recordBinding != nil && (a.recordBinding.required || supplied)
	run := func(transaction context.Context) (any, error) {
		here := *ctx
		here.Context = transaction
		here.actionReplacement = nil
		here.actionFeedback = &actionOutcome{}
		handler := a.handler
		if check {
			value, _ := identifier.(string)
			var err error
			handler, err = a.recordBinding.checked(&here, value)
			if err != nil {
				return nil, err
			}
		}

		if a.before != nil {
			if err := a.before(&here); err != nil {
				return nil, err
			}
		}
		result, err := handler.call(&here, arguments)
		if err != nil {
			return nil, err
		}
		if a.after != nil {
			if err := a.after(&here); err != nil {
				return nil, err
			}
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
	if a.transaction || check {
		result, err = runActionTransaction(ctx, run)
	} else {
		result, err = run(ctx.Context)
	}
	if rejectedStaleRecord(err) {
		return actionOutcome{outcome: "failure", message: staleRecordMessage}, nil
	}
	if err != nil {
		return resolveActionOutcome(nil, err)
	}

	feedback, reported := result.(actionOutcome)
	if !reported || feedback.outcome == "failure" {
		return result, nil
	}
	// Releasing a savepoint doesn't commit the enclosing transaction.
	if db.InTransaction(ctx) {
		feedback = actionOutcome{outcome: "unknown", message: "The transaction has not committed yet. Check the result before continuing."}
	}
	request, _ := memoOf(ctx).method.innermost()
	request.terminal = &feedback

	return feedback, nil
}

func markActionUncertain(ctx *Context) {
	request, _ := memoOf(ctx).method.innermost()
	request.terminal = &actionOutcome{outcome: "unknown", message: "Check the result before continuing."}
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
		return actionOutcome{outcome: "halt"}, nil
	case errors.Is(err, ErrCancel):
		return actionOutcome{outcome: "cancel"}, nil
	}

	return result, err
}

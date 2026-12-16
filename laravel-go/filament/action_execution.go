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

// After runs only when the handler succeeds.
func (a *ActionBase[Self]) After(after func(ctx *Context) error) Self {
	a.after = after
	return a.self
}

type actionOutcome struct {
	outcome string
	message string
	errors  *submissionErrors
}

// A failure travels through the transaction as an error to roll it back.
func (o *actionOutcome) Error() string { return o.message }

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

	run := func(transaction context.Context) (any, error) {
		here := *ctx
		here.Context = transaction
		here.actionReplacement = nil
		here.actionFeedback = &actionOutcome{}

		var result any
		var err error
		if a.before != nil {
			err = a.before(&here)
		}
		if err == nil && here.actionFeedback.outcome == "" {
			result, err = a.handler.call(&here, arguments)
		}
		if err == nil && here.actionFeedback.outcome == "" && a.after != nil {
			err = a.after(&here)
		}
		if err != nil {
			return nil, err
		}
		if feedback := here.actionFeedback; feedback.outcome != "" {
			if feedback.outcome == "failure" {
				return nil, feedback
			}

			return *feedback, nil
		}
		if a.handler.writes && a.actionSchema == nil {
			// Commit itself can fail after the write, in an after-commit callback.
			memoOf(ctx).method.terminal = &actionOutcome{outcome: "unknown", message: "Check the result before continuing."}
		}
		if here.actionReplacement != nil {
			return actionResult{result: result, replacement: here.actionReplacement}, nil
		}

		return result, nil
	}

	var result any
	var err error
	if a.transaction {
		result, err = runActionTransaction(ctx, run)
	} else {
		result, err = run(ctx.Context)
	}

	// Only partial and unknown outcomes return as values. Releasing a
	// savepoint doesn't commit the enclosing transaction.
	if feedback, ok := result.(actionOutcome); ok && err == nil {
		if db.InTransaction(ctx) {
			feedback = actionOutcome{outcome: "unknown", message: "The transaction has not committed yet. Check the result before continuing."}
		}
		request, _ := memoOf(ctx).method.innermost()
		request.terminal = &feedback

		return feedback, nil
	}

	return resolveActionOutcome(result, err)
}

// TransactionValue reports after-commit failures but returns success. Commit
// returns the failure so the action can't confirm work that didn't finish.
func runActionTransaction(ctx context.Context, run func(context.Context) (any, error)) (result any, err error) {
	transaction, err := db.From(ctx).Begin(ctx)
	if err != nil {
		return nil, err
	}
	// Rollback is a no-op after commit and also runs on panic.
	defer func() {
		if rollbackErr := transaction.Rollback(ctx); rollbackErr != nil {
			err = errors.Join(err, rollbackErr)
		}
	}()

	result, err = run(transaction.Context(ctx))
	if err != nil {
		return nil, err
	}
	if err := transaction.Commit(ctx); err != nil {
		return nil, err
	}

	return result, nil
}

func resolveActionOutcome(result any, err error) (any, error) {
	if err == nil {
		return result, nil
	}
	if feedback, ok := err.(*actionOutcome); ok { //nolint:errorlint // Only the exact callback error confirms a successful rollback.
		return *feedback, nil
	}

	// A rollback failure is joined to the callback error. A join of
	// ordinary client errors alone still carries the application's status.
	group, joined := errors.AsType[interface {
		error
		Unwrap() []error
	}](err)
	_, afterCommit := errors.AsType[*db.AfterCommitError](err)
	if afterCommit || (joined && len(group.Unwrap()) > 1 && slices.ContainsFunc(group.Unwrap(), func(cause error) bool {
		return web.StatusOf(cause) >= http.StatusInternalServerError
	})) {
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

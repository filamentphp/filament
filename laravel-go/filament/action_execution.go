package filament

import (
	"context"
	"errors"
	"fmt"
	"slices"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/rate"
)

var (
	// ErrHalt rolls back the action and leaves its editor open.
	ErrHalt = errors.New("filament: action halted")
	// ErrCancel rolls back the action and dismisses its editor.
	ErrCancel = errors.New("filament: action cancelled")
)

// AuthorizeUsing hides denied actions and checks access again on requests.
func (a *Action) AuthorizeUsing(authorize func(*Context) error) *Action {
	a.authorize = authorize
	return a
}

// RateLimit sets per-user limits, by IP for guests. Call without arguments to clear.
func (a *Action) RateLimit(limits ...rate.Limit) *Action {
	a.limits = slices.Clone(limits)
	return a
}

// DatabaseTransaction wraps both hooks and the action handler in one transaction.
func (a *Action) DatabaseTransaction(enabled bool) *Action {
	a.transaction = enabled
	return a
}

// ValidateParentForm checks the surrounding draft without submitting it.
func (a *Action) ValidateParentForm(validate bool) *Action {
	a.validateParent = validate
	return a
}

// Before runs after validation and before the action handler.
func (a *Action) Before(before func(*Context) error) *Action {
	a.before = before
	return a
}

// After runs only when the handler returned no error.
func (a *Action) After(after func(*Context) error) *Action {
	a.after = after
	return a
}

type actionOutcome string

type actionReplacement struct {
	Action    string         `json:"action"`
	Arguments map[string]any `json:"arguments,omitempty"`
}

type actionResult struct {
	result      any
	replacement *actionReplacement
}

func (a *Action) execute(ctx *Context, arguments map[string]any) (any, error) {
	if len(a.limits) > 0 {
		request := ctx.Request()
		identity := "ip:" + request.IP()
		if user := auth.ID(request); user != "" {
			identity = "user:" + user
		}
		key := fmt.Sprintf("filament:%q:%q:%q", request.URL.Path, a.key, identity)
		if _, err := rate.Attempt(ctx, key, a.limits[0], a.limits[1:]...); err != nil {
			return nil, err
		}
	}

	run := func(transaction context.Context) (any, error) {
		here := *ctx
		here.Context = transaction
		here.actionReplacement = nil
		if a.before != nil {
			if err := a.before(&here); err != nil {
				return nil, err
			}
		}
		result, err := a.handler.call(&here, arguments)
		if err == nil && a.after != nil {
			err = a.after(&here)
		}
		if err == nil && here.actionReplacement != nil {
			return actionResult{result: result, replacement: here.actionReplacement}, nil
		}

		return result, err
	}
	var result any
	var err error
	if a.transaction {
		result, err = db.TransactionValue(ctx, run)
	} else {
		result, err = run(ctx.Context)
	}

	// Don't consume interruptions until the transaction has rolled back.
	switch {
	case errors.Is(err, ErrHalt):
		return actionOutcome("halt"), nil
	case errors.Is(err, ErrCancel):
		return actionOutcome("cancel"), nil
	}

	return result, err
}

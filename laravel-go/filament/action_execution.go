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

// After runs only when the handler returned no error.
func (a *ActionBase[Self]) After(after func(ctx *Context) error) Self {
	a.after = after
	return a.self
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

	// Don't consume interruptions until the transaction has rolled back.
	if a.transaction {
		return resolveActionOutcome(db.TransactionValue(ctx, run))
	}

	return resolveActionOutcome(run(ctx.Context))
}

func resolveActionOutcome(result any, err error) (any, error) {
	switch {
	case errors.Is(err, ErrHalt):
		return actionOutcome("halt"), nil
	case errors.Is(err, ErrCancel):
		return actionOutcome("cancel"), nil
	}

	return result, err
}

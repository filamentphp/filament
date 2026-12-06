package filament

import (
	"context"
)

// Context is what a callback runs with, such as a select's
// [Select.WithOptionsUsing]: the request, and the values of the form around
// the component. Callbacks take it as their only argument besides their own
// input, so Filament can add to it without changing their signatures.
//
// It is the request's context.Context, as a handler's *web.Request is, so pass
// it to the database, the cache, and auth the same way. Like a request, don't
// keep it after the callback returns.
type Context struct {
	context.Context

	// State holds the values of the form around the component, which are
	// empty outside a form. They come from the browser without validation, so
	// authorize the user before querying with them. Each callback gets its
	// own copy, and Filament sends the browser the values that a hook, such
	// as one from [TextInput.WithAfterStateUpdated], changes in it.
	State FormState

	// Old is, in an after-state-updated hook, the field's value before the
	// change: the value the server last saw, or nil when the browser didn't
	// send one. Elsewhere it's nil. Like State, it comes from the browser, so
	// use it to compare values, such as to keep a slug the user edited, and
	// not to authorize anything.
	Old any
}

// newContext returns the context of a callback for the request ctx, with its
// own copy of state.
func newContext(ctx context.Context, state FormState) *Context {
	if parent, ok := ctx.(*Context); ok {
		ctx = parent.Context
	}

	copied := FormState{}
	for name, value := range state {
		copied[name] = cloneValue(value)
	}

	return &Context{Context: ctx, State: copied}
}

// cloneValue copies the lists and objects in value, so a callback that
// changes one in place doesn't change another callback's copy.
func cloneValue(value any) any {
	switch value := value.(type) {
	case []any:
		copied := make([]any, len(value))
		for index, item := range value {
			copied[index] = cloneValue(item)
		}

		return copied
	case map[string]any:
		copied := make(map[string]any, len(value))
		for name, item := range value {
			copied[name] = cloneValue(item)
		}

		return copied
	default:
		return value
	}
}

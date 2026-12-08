package filamentlaravel

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"unicode/utf8"

	"go.laravel.com/web"
)

// Context is what a callback runs with, such as a select's
// [Select.Options] callback: the request, and the values of the form around
// the component. Callbacks take it as their only argument besides their own
// input, so Filament can add to it without changing their signatures.
//
// It is the request's context.Context, as a handler's *web.Request is, so pass
// it to the database, the cache, and auth the same way. Like a request, don't
// keep it after the callback returns.
//
// Within one request, the callbacks that work out a form's components and
// whether its fields are hidden or disabled run once each time the values
// change, not once for each field or item, and a form fills once. A submit
// that succeeded runs them again.
type Context struct {
	context.Context

	// State holds the values of the form around the component, which are
	// empty outside a form. They come from the browser without validation, so
	// authorize the user before querying with them. Each callback gets its
	// own copy, and Filament sends the browser the values that a hook, such
	// as one from [TextInput.AfterStateUpdated], changes in it.
	State FormState

	// Old is, in an after-state-updated hook, the field's value before the
	// change: the value the server last saw, or nil when the browser didn't
	// send one. Elsewhere it's nil. Like State, it comes from the browser, so
	// use it to compare values, such as to keep a slug the user edited, and
	// not to authorize anything.
	Old any

	where        where
	binding      *bindingScope
	replacements map[*bindingScope]any
}

// where is where a callback's component is in its form: the state path of
// the container around it, which [Context.Get] reads relative paths from,
// and for a field, its own state path, and whether a component around it,
// such as a repeater, hides or disables it. disabled and locked start from
// whether a component around the form disables it.
type where struct {
	container []string
	path      string
	hidden    bool
	disabled  bool
	// rendersHidden is whether a component around it is hidden by a
	// setting the browser can't follow, so it renders hidden; locked
	// whether one is disabled by such a setting, or the form is; and
	// disabledWhen the Expressions that disable the components around it.
	rendersHidden bool
	locked        bool
	disabledWhen  []*expressionNode
	// tree is the form's components, resolved for the request, whose
	// withheld values an [Expression] reads as nil, or nil outside a form.
	tree *tree
}

// Request returns the current HTTP request, or nil outside request execution.
// Route and query parameters remain untrusted selectors until scoped lookup
// and authorization succeed.
func (c *Context) Request() *web.Request {
	if memo := memoOf(c); memo != nil {
		return memo.request
	}

	return nil
}

// Get returns the value at the state path path relative to the component's
// container, such as a sibling field's name, or nil when the form has none.
// Each leading `../` leaves one level of the container, such as a repeater
// item, and a leading `/` starts from the form. Outside repeaters and
// components with a state path, it reads the same as State.
func (c *Context) Get(path string) any {
	return c.State.Get(relative(c.where.container, nil, path))
}

// String returns the text value at the state path path relative to the
// component's container, as [Context.Get] reads it, or "" when it's empty or
// not text.
func (c *Context) String(path string) string {
	return c.State.String(relative(c.where.container, nil, path))
}

// Set sets the value at the state path path relative to the component's
// container, as [Context.Get] reads it.
func (c *Context) Set(path string, value any) {
	c.State.Set(relative(c.where.container, nil, path), value)
}

// newContext returns the context of a callback for the request ctx, with its
// own copy of state, for the component that ctx is for, if any.
func newContext(ctx context.Context, state FormState) *Context {
	return at(ctx, whereOf(ctx), copyState(state))
}

// at returns the context for the component where, with state as it is,
// without a copy.
func at(ctx context.Context, where where, state FormState) *Context {
	var binding *bindingScope
	if parent, ok := ctx.(*Context); ok {
		binding = parent.binding
		ctx = parent.Context
	}

	return &Context{Context: ctx, State: state, where: where, binding: binding}
}

// whereOf returns where the component that ctx is for is, or nothing when
// ctx isn't a [Context].
func whereOf(ctx context.Context) where {
	if parent, ok := ctx.(*Context); ok {
		return parent.where
	}

	return where{}
}

// copyState returns a copy of state, with its own lists, objects and items.
func copyState(state FormState) FormState {
	copied := FormState{}
	for name, value := range state {
		copied[name] = cloneValue(value)
	}

	return copied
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
	case Items:
		copied := make(Items, len(value))
		for index, item := range value {
			values, _ := cloneValue(item.Values).(map[string]any)
			copied[index] = Item{Key: item.Key, Values: values}
		}

		return copied
	default:
		return value
	}
}

// normalize returns value as JSON decodes it, with numbers as `json.Number`,
// so a number a hook sets compares with the text the browser sends. Items
// stay as they are, in order, and so does a value JSON already decoded, such
// as the browser's, so only values a hook set make the round trip.
func normalize(value any) (any, error) {
	if _, isItems := value.(Items); isItems || normalized(value) {
		return value, nil
	}

	wrapped, err := jsonValues(map[string]any{"value": value})
	if err != nil {
		return nil, err
	}

	return wrapped["value"], nil
}

// normalized reports whether value is already as JSON decodes it with
// numbers as `json.Number`: nil, a bool, a json.Number, valid UTF-8 text, or
// a list or an object of those, nested no deeper than JSON input may be.
func normalized(value any) bool {
	return normalizedWithin(value, maxNormalizedDepth)
}

// maxNormalizedDepth is deeper than the request body may nest, so a value a
// hook set that nests further, such as one that holds itself, makes the JSON
// round trip, which reports it.
const maxNormalizedDepth = 100

func normalizedWithin(value any, depth int) bool {
	if depth == 0 {
		return false
	}

	switch value := value.(type) {
	case nil, bool, json.Number:
		return true
	case string:
		return utf8.ValidString(value)
	case []any:
		for _, item := range value {
			if !normalizedWithin(item, depth-1) {
				return false
			}
		}

		return true
	case map[string]any:
		for key, item := range value {
			if !utf8.ValidString(key) || !normalizedWithin(item, depth-1) {
				return false
			}
		}

		return true
	}

	return false
}

var errNotAnObject = errors.New("the value isn't a JSON object")

// jsonValues returns value as it encodes to a JSON object, with numbers as
// `json.Number`, so large IDs keep their digits. null returns nil.
func jsonValues(value any) (map[string]any, error) {
	raw, err := json.Marshal(value)
	if err != nil {
		return nil, err
	}

	decoder := json.NewDecoder(bytes.NewReader(raw))
	decoder.UseNumber()

	var decoded any
	if err := decoder.Decode(&decoded); err != nil {
		return nil, err
	}

	switch decoded := decoded.(type) {
	case map[string]any:
		return decoded, nil
	case nil:
		return nil, nil
	default:
		return nil, errNotAnObject
	}
}

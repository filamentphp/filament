package filament

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"reflect"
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
	State *FormState

	mount             map[string]any
	parentData        *FormState
	actionReplacement *actionReplacement

	// Old is, in an after-state-updated hook, the field's value before the
	// change: the value the server last saw, or nil when the browser didn't
	// send one. Elsewhere it's nil. Like State, it comes from the browser, so
	// use it to compare values, such as to keep a slug the user edited, and
	// not to authorize anything.
	Old any

	where        where
	subject      *subjectScope
	itemSubjects map[string]*subjectScope
	replacements map[*subjectScope]any
	itemKey      string
	itemIndex    int
}

// MountArguments returns an isolated copy of the untrusted opening arguments.
func (c *Context) MountArguments() map[string]any {
	arguments, _ := cloneValue(c.mount).(map[string]any)

	return arguments
}

// ReplaceAction asks the browser to open a sibling dialog after this action
// succeeds. Pass a nonempty local key and nil for no arguments. The last call wins.
func (c *Context) ReplaceAction(action string, arguments map[string]any) {
	if action == "" {
		panic("filament: a replacement action key cannot be empty")
	}
	copied, _ := cloneValue(arguments).(map[string]any)
	c.actionReplacement = &actionReplacement{Action: action, Arguments: copied}
}

// ParentData returns a copy of the enclosing form's validated, transformed
// submission, or nil when the action didn't request parent validation.
func (c *Context) ParentData() map[string]any {
	if c.parentData == nil {
		return nil
	}

	return c.parentData.All()
}

// AncestorDraft returns a copy of an outer surface owner's unvalidated state,
// starting at one for the immediate owner, or nil if that level doesn't exist.
func (c *Context) AncestorDraft(level int) *FormState {
	if level < 1 {
		return nil
	}
	for range level {
		memo := memoOf(c)
		if memo == nil || memo.owner == nil {
			return nil
		}
		c = memo.owner
	}

	return copyState(c.State)
}

// ItemKey returns the nearest item's stable key or an empty string outside an item.
func (c *Context) ItemKey() string { return c.itemKey }

// ItemIndex returns that item's zero-based position, or -1 outside an item.
func (c *Context) ItemIndex() int {
	if c.itemKey == "" {
		return -1
	}

	return c.itemIndex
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
func newContext(ctx context.Context, state *FormState) *Context {
	return at(ctx, whereOf(ctx), copyState(state))
}

// at returns the context for the component where, with state as it is,
// without a copy.
func at(ctx context.Context, where where, state *FormState) *Context {
	var subject *subjectScope
	var mount map[string]any
	var itemKey string
	var itemIndex int
	if parent, ok := ctx.(*Context); ok {
		subject = parent.subject
		mount = parent.mount
		itemKey, itemIndex = parent.itemKey, parent.itemIndex
		ctx = parent.Context
	}

	return &Context{Context: ctx, State: state, where: where, subject: subject, itemKey: itemKey, itemIndex: itemIndex, mount: mount}
}

// whereOf returns where the component that ctx is for is, or nothing when
// ctx isn't a [Context].
func whereOf(ctx context.Context) where {
	if parent, ok := ctx.(*Context); ok {
		return parent.where
	}

	return where{}
}

// copyState forks the immutable tree with an independent write handle.
func copyState(state *FormState) *FormState {
	values := state.values()
	if values == nil {
		values = map[string]any{}
	}

	return &FormState{root: values}
}

// cloneValue copies the lists and objects in value, so a callback that
// changes one in place doesn't change another callback's copy.
func cloneValue(value any) any {
	if value == nil {
		return nil
	}

	return cloneReflect(reflect.ValueOf(value), map[cloneVisit]reflect.Value{}, false).Interface()
}

// cloneStateValue owns values before they enter a shared snapshot. Opaque
// native objects become their JSON data instead of sharing private buffers.
func cloneStateValue(value any) any {
	if value == nil {
		return nil
	}

	return cloneStateReflect(reflect.ValueOf(value), map[cloneVisit]reflect.Value{}).Interface()
}

type cloneVisit struct {
	typeOf  reflect.Type
	pointer uintptr
	length  int
}

func visitOf(value reflect.Value) cloneVisit {
	visit := cloneVisit{typeOf: value.Type(), pointer: value.Pointer()}
	if value.Kind() == reflect.Slice {
		visit.length = value.Len()
	}

	return visit
}

// Native values keep their types unless private references prevent detaching
// them on entry. Invalid values still reach the existing JSON error boundary.
func cloneStateReflect(value reflect.Value, visited map[cloneVisit]reflect.Value) reflect.Value {
	// These containers can detach each element independently.
	switch value.Interface().(type) {
	case map[string]any, []any, Items:
		return cloneReflect(value, visited, true)
	}

	if hasOpaqueState(value, map[cloneVisit]bool{}) {
		if normalized, err := normalize(value.Interface()); err == nil {
			if normalized == nil {
				return reflect.Zero(reflect.TypeFor[any]())
			}

			return reflect.ValueOf(normalized)
		}

		return cloneReflect(value, visited, false)
	}

	return cloneReflect(value, visited, true)
}

// Remember references so cyclic values do not overflow while being copied.
func cloneReflect(value reflect.Value, visited map[cloneVisit]reflect.Value, normalizeOpaque bool) reflect.Value {
	switch value.Kind() {
	case reflect.Interface:
		if value.IsNil() {
			return reflect.Zero(value.Type())
		}
		if normalizeOpaque && value.Type().NumMethod() == 0 {
			return cloneStateReflect(value.Elem(), visited)
		}
		copied := reflect.New(value.Type()).Elem()
		copied.Set(cloneReflect(value.Elem(), visited, normalizeOpaque))

		return copied
	case reflect.Map, reflect.Slice, reflect.Pointer:
		if value.IsNil() {
			return reflect.Zero(value.Type())
		}
		visit := visitOf(value)
		if copied, ok := visited[visit]; ok {
			return copied
		}
		var copied reflect.Value
		switch value.Kind() {
		case reflect.Map:
			copied = reflect.MakeMapWithSize(value.Type(), value.Len())
		case reflect.Slice:
			copied = reflect.MakeSlice(value.Type(), value.Len(), value.Len())
		case reflect.Pointer:
			copied = reflect.New(value.Type().Elem())
		}
		visited[visit] = copied
		switch value.Kind() {
		case reflect.Map:
			iterator := value.MapRange()
			for iterator.Next() {
				copied.SetMapIndex(cloneReflect(iterator.Key(), visited, normalizeOpaque), cloneReflect(iterator.Value(), visited, normalizeOpaque))
			}
		case reflect.Slice:
			for index := range value.Len() {
				copied.Index(index).Set(cloneReflect(value.Index(index), visited, normalizeOpaque))
			}
		case reflect.Pointer:
			copied.Elem().Set(cloneReflect(value.Elem(), visited, normalizeOpaque))
		}

		return copied
	case reflect.Struct, reflect.Array:
		copied := reflect.New(value.Type()).Elem()
		copied.Set(value)
		if value.Kind() == reflect.Array {
			for index := range value.Len() {
				copied.Index(index).Set(cloneReflect(value.Index(index), visited, normalizeOpaque))
			}
		} else {
			for index := range value.NumField() {
				if copied.Field(index).CanSet() && value.Field(index).CanInterface() {
					copied.Field(index).Set(cloneReflect(value.Field(index), visited, normalizeOpaque))
				}
			}
		}

		return copied
	default:
		return value
	}
}

// Only `any` can hold arbitrary JSON on its own. A typed interface needs
// its enclosing value normalized if its concrete contents can't be copied.
func hasOpaqueState(value reflect.Value, visited map[cloneVisit]bool) bool {
	switch value.Kind() {
	case reflect.Map, reflect.Slice, reflect.Pointer:
		visit := visitOf(value)
		if visited[visit] {
			return false
		}
		visited[visit] = true
	}

	switch value.Kind() {
	case reflect.Interface:
		return value.Type().NumMethod() > 0 && !value.IsNil() && hasOpaqueState(value.Elem(), visited)
	case reflect.Pointer:
		if value.IsNil() {
			return hasOpaqueState(reflect.Zero(value.Type().Elem()), visited)
		}

		return hasOpaqueState(value.Elem(), visited)
	case reflect.Array, reflect.Slice:
		for index := range value.Len() {
			if hasOpaqueState(value.Index(index), visited) {
				return true
			}
		}
	case reflect.Map:
		iterator := value.MapRange()
		for iterator.Next() {
			if hasOpaqueState(iterator.Key(), visited) || hasOpaqueState(iterator.Value(), visited) {
				return true
			}
		}
	case reflect.Struct:
		for index := range value.NumField() {
			field := value.Type().Field(index)
			if !field.IsExported() && hasStateReferences(field.Type) {
				return true
			}
			if field.IsExported() && hasOpaqueState(value.Field(index), visited) {
				return true
			}
		}
	}

	return false
}

func hasStateReferences(valueType reflect.Type) bool {
	switch valueType.Kind() {
	case reflect.Pointer, reflect.UnsafePointer, reflect.Map, reflect.Slice, reflect.Interface, reflect.Chan, reflect.Func:
		return true
	case reflect.Array:
		return hasStateReferences(valueType.Elem())
	case reflect.Struct:
		for index := range valueType.NumField() {
			if hasStateReferences(valueType.Field(index).Type) {
				return true
			}
		}
	}

	return false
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

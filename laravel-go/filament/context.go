package filament

import (
	"context"
	"errors"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/web"
)

// Context is what a callback runs with, such as a select's
// options callback: the request, and the values of the form around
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
	// as one from [FieldBase.AfterStateUpdated], changes in it.
	State *FormState

	mount             map[string]any
	parentData        *FormState
	tableFilters      map[string]any
	itemState         func(path string, validate bool) (map[string]any, error)
	recordAction      *recordActionTarget
	validateSchema    func(key string) error
	saveFormComponent func(ctx *Context, key string) error
	actionReplacement *actionReplacement
	actionFeedback    *actionOutcome
	actionFields      []Component
	actionInputPaths  []string

	// Old is, in an after-state-updated hook, the field's value before the
	// change: the value the server last saw, or nil when the browser didn't
	// send one. Elsewhere it's nil. Like State, it comes from the browser, so
	// use it to compare values, such as to keep a slug the user edited, and
	// not to authorize anything.
	Old any

	laterUpdates  []string
	where         where
	subject       *subjectScope
	replicaSource *subjectScope
	itemIndexes   map[string]int
	replacements  map[*subjectScope]any
	itemKey       string
	itemIndex     int
	repeater      parentRepeater
	uploadScope   string
	// collections are the form's fields with items by state path, which
	// convert what Get returns, or nil when State holds submitted values.
	collections map[string]Field
}

// parentRepeater is the nearest field with items around a component, and the
// item of it that holds the component, or nothing outside one.
type parentRepeater struct {
	field     Field
	index     int
	path      string
	itemKey   string
	itemIndex int
}

// MountArguments returns a copy of the untrusted opening arguments. In a
// form's submit handler, submitter arguments override matching opening keys.
func (c *Context) MountArguments() map[string]any {
	arguments, _ := cloneValue(c.mount).(map[string]any)

	return arguments
}

// Success clears earlier feedback from the action's handler or hooks. It is the default.
// The last report wins without stopping the action or rolling back its transaction.
// Like Failure, PartialSuccess and Unknown, it panics outside an action handler or hook.
func (c *Context) Success() { c.reportOutcome("", "") }

// Failure reports that the action failed. See [Context.Success].
func (c *Context) Failure(message string) {
	c.reportOutcome("failure", message)
}

// PartialSuccess reports that only part of the action succeeded. See [Context.Success].
func (c *Context) PartialSuccess(message string) {
	c.reportOutcome("partialSuccess", message)
}

// Unknown reports what could not be confirmed. See [Context.Success].
func (c *Context) Unknown(message string) {
	c.reportOutcome("unknown", message)
}

func (c *Context) reportOutcome(outcome, message string) {
	if c.actionFeedback == nil {
		panic("filament: only an action can report an outcome")
	}
	*c.actionFeedback = actionOutcome{outcome: outcome, message: message}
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

// TableFilters returns a copy of the table's validated, applied filters, or
// nil when the action didn't request access through AccessTableFilters.
func (c *Context) TableFilters() map[string]any {
	filters, _ := cloneValue(c.tableFilters).(map[string]any)

	return filters
}

// AncestorDrafts returns copies of the unvalidated state of earlier surface
// owners, outermost first, excluding the current state.
func (c *Context) AncestorDrafts() []map[string]any {
	var drafts []map[string]any
	for memo := memoOf(c); memo != nil && memo.owner != nil; memo = memoOf(memo.owner) {
		drafts = append(drafts, copyState(memo.owner.State).All())
	}
	slices.Reverse(drafts)

	return drafts
}

// Clone gives a setting callback its own copy of the current form state,
// preserving the request, subject and relative paths without sharing writes.
func (c *Context) Clone() *Context { return newContext(c, c.State) }

// ValidateSchema applies field conversions, defaults and protections to the
// draft and checks the fields inside a component without submitting the form.
// Choose the key on the server: an absolute component key, "." for the
// writing method's owner, or "./delivery" for its child, even in a repeater
// item. Return the error from the method to send field errors to the browser.
func (c *Context) ValidateSchema(key string) error {
	if c.validateSchema == nil {
		return errors.New("filament: validating a schema requires a writing method inside a form")
	}

	return c.validateSchema(key)
}

// ItemKey returns the key in item schema, subject, guard, upload and action callbacks
// or inside a display item. Check ItemIndex to distinguish an empty map key
// from no item.
func (c *Context) ItemKey() string { return c.itemKey }

// UploadScope returns the upload's scope, from [Upload.ScopeUsing] or the
// signed-in user, in an [Upload.ResolveExistingUsing] callback. Elsewhere
// it's "".
func (c *Context) UploadScope() string { return c.uploadScope }

// ItemIndex returns that item's zero-based position, or -1 outside an item.
func (c *Context) ItemIndex() int {
	if c.itemKey == "" && !c.where.entryScope.displayItem {
		return -1
	}

	return c.itemIndex
}

// ParentRepeater returns the nearest repeater, or other field with items,
// whose item holds the component, even through layout components and nested
// items, or nil outside one.
func (c *Context) ParentRepeater() Field { return c.repeater.field }

// ParentRepeaterStatePath returns the absolute state path of
// [Context.ParentRepeater], such as `teams.0.members`, or "" outside one.
func (c *Context) ParentRepeaterStatePath() string { return c.repeater.path }

// ParentRepeaterItemKey returns the key of the [Context.ParentRepeater] item
// that holds the component, or "" outside one.
func (c *Context) ParentRepeaterItemKey() string { return c.repeater.itemKey }

// ParentRepeaterItemState validates only the fields of the
// [Context.ParentRepeater] item that holds the component, and returns that
// item's values as the submit handler would receive them, after their
// SubmitUsing callbacks. Validation errors stop the action and show on the
// item's fields. It works only while a writing method inside the item runs,
// such as an action's.
func (c *Context) ParentRepeaterItemState() (map[string]any, error) {
	return c.parentRepeaterItemState(true)
}

// ParentRepeaterItemStateSnapshot returns the item's values as
// [Context.ParentRepeaterItemState] does, without validating them.
func (c *Context) ParentRepeaterItemStateSnapshot() (map[string]any, error) {
	return c.parentRepeaterItemState(false)
}

func (c *Context) parentRepeaterItemState(validate bool) (map[string]any, error) {
	if c.repeater.field == nil || c.itemState == nil {
		return nil, errors.New("filament: a repeater item's state is only available while an action inside the item runs")
	}

	return c.itemState(c.repeater.itemDataPath(), validate)
}

func (r parentRepeater) itemDataPath() string {
	if r.field == nil {
		return ""
	}
	path := join(r.path, r.itemKey)
	if data := r.field.ItemDataPath(); data != "" {
		return join(path, data)
	}

	return path
}

// ParentRepeaterItemIndex returns the zero-based position of that item, or
// -1 outside one.
func (c *Context) ParentRepeaterItemIndex() int {
	if c.repeater.field == nil {
		return -1
	}

	return c.repeater.itemIndex
}

// where is where a callback's component is in its form: the state path of
// the container around it, which [Context.Get] reads relative paths from,
// and for a field, its own state path, and whether a component around it,
// such as a repeater, hides or disables it. disabled and locked start from
// whether a component around the form disables it.
type where struct {
	key        string
	container  []string
	path       string
	hidden     bool
	disabled   bool
	entryScope entryScope
	// A view action projects entry values without replacing the callback's model.
	displayValues map[string]any
	// entryState is local to an entry's render, including its prop callbacks.
	entryState  any
	columnState any
	// columnRecord is the row a column's cell displays.
	columnRecord *Record
	tableLayout  *tableLayoutContext
	// loadedState is a lazy-loaded state group's value for the entry rendered.
	loadedState *loadedEntryState
	// Only the hidden field's own `ValidateState()` can inspect its uploads.
	validatingHidden bool
	// Distinct reads these after every sibling has converted its own value.
	validationValues *FormState
	// When only this item validates, its siblings haven't run cleanup.
	validatingItem bool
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
	// Unkeyed controls in a table layout cannot look up their enclosing table by key.
	table *Table
	// Defaults must fit the remaining form budget before allocating rows.
	checkDefaultItems func(int) error
	// inMenu is whether an action group's dropdown menu draws the action, and
	// triggers the defaults its parent gives the actions directly inside it.
	inMenu   bool
	triggers slotTriggers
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

// PanelID returns the ID of the panel handling the request, such as "admin",
// or "" outside one.
func (c *Context) PanelID() string {
	for memo := memoOf(c); memo != nil; memo = memoOf(memo.owner) {
		if memo.panel != nil {
			return memo.panel.id
		}
		if memo.owner == nil {
			break
		}
	}
	if tenant, ok := c.Value(tenantKey{}).(*identifiedTenant); ok {
		return tenant.panel.id
	}

	return ""
}

// Inside returns a context whose relative paths start inside the named child.
func (c *Context) Inside(path string) *Context {
	inside := *c
	inside.where.container = with(c.where.container, path)

	return &inside
}

// Get returns the value at the state path path relative to the component's
// container, such as a sibling field's name, or nil when the form has none.
// Each leading `../` leaves one level of the container, such as a repeater
// item, and a leading `/` starts from the form. Outside repeaters and
// components with a state path, it reads the same as State, except that a
// field can convert its value, as a key-value field reads as a map of its
// keys to their values.
func (c *Context) Get(path string) any {
	path = relative(c.where.container, nil, path)
	value := c.State.Get(path)
	if field := c.collections[path]; field != nil {
		return field.CallbackState(value)
	}

	return value
}

// String returns the text value at the state path path relative to the
// component's container, as [Context.Get] reads it, or "" when it's empty or
// not text.
func (c *Context) String(path string) string {
	value, _ := c.Get(path).(string)

	return value
}

// Set sets the value at the state path path relative to the component's
// container, as [Context.Get] reads it.
func (c *Context) Set(path string, value any) {
	path = relative(c.where.container, nil, path)
	if field := c.collections[path]; field != nil {
		value = writtenTexts(field, value)
	}
	c.State.Set(path, value)
}

// newContext returns the context of a callback for the request ctx, with its
// own copy of state, for the component that ctx is for, if any.
func newContext(ctx context.Context, state *FormState) *Context {
	place := whereOf(ctx)
	if state == nil {
		// A callback without form state must not see browser-supplied item
		// keys through the resolved tree either.
		place.tree = nil
	}

	return at(ctx, place, copyState(state))
}

// at returns the context for the component where, with state as it is,
// without a copy.
func at(ctx context.Context, where where, state *FormState) *Context {
	var subject *subjectScope
	var replicaSource *subjectScope
	var mount map[string]any
	var itemKey string
	var itemIndex int
	var repeater parentRepeater
	var itemState func(string, bool) (map[string]any, error)
	var collections map[string]Field
	if parent, ok := ctx.(*Context); ok {
		subject = parent.subject
		replicaSource = parent.replicaSource
		mount = parent.mount
		itemKey, itemIndex = parent.itemKey, parent.itemIndex
		repeater = parent.repeater
		itemState = parent.itemState
		collections = parent.collections
		ctx = parent.Context
	}

	return &Context{Context: ctx, State: state, where: where, subject: subject, replicaSource: replicaSource, itemKey: itemKey, itemIndex: itemIndex, repeater: repeater, mount: mount, itemState: itemState, collections: collections}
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

func normalize(value any) (any, error) {
	if _, ok := value.(Items); ok {
		return value, nil
	}

	return wire.Normalize(value)
}

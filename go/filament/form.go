package filament

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/web"
)

// Form is a form in a page's schema. Its submit method, which the browser
// calls when the user saves, runs the hooks of the changes not yet sent,
// validates the fields' values and passes them to the [Form.WithSubmit]
// handler.
type Form struct {
	key         string
	schema      []Component
	submitLabel prop[string]
	fill        func(ctx *Context) (any, error)
	submit      func(ctx *Context) error
	maxItems    prop[int]
}

// NewForm returns a form. key addresses it and, after it, the components
// inside it, such as `settings.city`. Its fields' state paths start again from
// the form, which holds their state.
func NewForm(key string) *Form {
	return &Form{key: key, submitLabel: fixed("Save"), maxItems: fixed(DefaultFormMaxItems)}
}

// WithSchema sets the fields and other components inside the form.
func (f *Form) WithSchema(components ...Component) *Form {
	f.schema = slices.Clone(components)

	return f
}

// DefaultFormMaxItems is the most items a form's fields with items hold
// together from a request, unless [Form.WithMaxItems] sets another.
const DefaultFormMaxItems = 500

// WithMaxItems sets the most items the form's fields with items, such as
// nested repeaters, hold together from a request, [DefaultFormMaxItems] until
// it's set. A request with more fails with a 422. Each field's own
// [Field.MaxItems] applies too.
func (f *Form) WithMaxItems(maxItems int) *Form {
	f.maxItems = fixed(maxItems)

	return f
}

// WithMaxItemsUsing works out the most items the form's fields with items
// hold together from ctx each time a request needs it, as WithMaxItems sets
// it.
func (f *Form) WithMaxItemsUsing(maxItems func(ctx *Context) (int, error)) *Form {
	f.maxItems = using(maxItems)

	return f
}

// WithSubmitLabel sets the label of the submit button.
func (f *Form) WithSubmitLabel(label string) *Form {
	f.submitLabel = fixed(label)

	return f
}

// WithSubmitLabelUsing works out the label of the submit button from ctx and
// the form's initial state each time the page renders, such as "Create" or
// "Save" for a new or an existing record.
func (f *Form) WithSubmitLabelUsing(label func(ctx *Context) (string, error)) *Form {
	f.submitLabel = using(label)

	return f
}

// WithFillUsing loads the form's initial values each time the page renders,
// such as a record's attributes. fill returns a value that encodes to a JSON
// object, or nil; fields without a value there use their defaults. Each field
// converts its value to the type the frontend sends, so a select's numbers,
// such as integer IDs, become text.
func (f *Form) WithFillUsing(fill func(ctx *Context) (any, error)) *Form {
	f.fill = fill

	return f
}

// WithSubmit handles a valid submission. values receives the values of the
// form's enabled, visible fields that are submitted, nested by state path,
// each after its WithSubmittedStateUsing callback, and each repeater's as a
// list of its items, decoded into T, such as a struct with a json-tagged
// field for each one; so does ctx.State, as a [FormState]. The form then
// shows the values that [Form.WithFillUsing] loads.
//
// An empty text input and an empty single select submit null, which leaves
// their fields in T at their zero value, or nil for a pointer. A field that
// isn't submitted, such as a disabled or hidden one, is missing, which leaves
// its field in T the same, so a handler that saves the whole of T overwrites
// it. Values that don't decode into T fail the request with a 500, since T
// doesn't fit the form.
// An error that submit returns reaches web.Fail unchanged, so a web.Errorf
// error sets the response's status, except a *web.InputError, whose
// messages show under the fields whose state paths it names, as validation
// messages do.
func (f *Form) WithSubmit[T any](submit func(ctx *Context, values T) error) *Form {
	f.submit = func(ctx *Context) error {
		var values T
		if err := ctx.State.Decode(&values); err != nil {
			return fmt.Errorf("the form's state doesn't fit its submit handler's type: %w", err)
		}

		return submit(ctx, values)
	}

	return f
}

// Node returns the form without its values, which come from
// [Form.WithFillUsing] when its page renders it.
func (f *Form) Node() Node {
	state := map[string]any{}

	// The fields outside repeaters, whose items come with the values.
	if resolved, err := resolveTree(f.schema, nil, resolveMode{}); err == nil {
		for _, index := range resolved.fields() {
			if path := resolved.entries[index].path; !slices.Contains(strings.Split(path, "."), "*") {
				state[path] = nil
			}
		}
	}

	return Node{Type: "form", Key: f.key, Props: formProps{State: state, SubmitLabel: f.submitLabel.value}, Schema: nodes(f.schema)}
}

// formProps are the props of a form, as `FormProps` in `ui/core/contract.ts`
// types them.
type formProps struct {
	State       map[string]any `json:"state"`
	SubmitLabel string         `json:"submitLabel"`
}

// tree returns the form's components resolved for state, the values of the
// form whose absolute key is key. Two components with the same key, which
// only a [DynamicContainer] can make once the app started, fail the request.
func (f *Form) tree(ctx context.Context, key string, state FormState) (*tree, error) {
	if resolved := memoOf(ctx).tree(key, state); resolved != nil {
		resolved.forget()

		return resolved, nil
	}

	resolved, err := resolveTree(f.schema, levels(key), resolveMode{live: true, ctx: ctx, state: state})
	if err != nil {
		return nil, err
	}

	if repeated := resolved.duplicateKeys(); len(repeated) > 0 {
		return nil, fmt.Errorf("filament: more than one component of the form %q has the key %q", key, repeated[0])
	}

	memoOf(ctx).keepTree(key, resolved)

	return resolved, nil
}

// render returns the form as its page sends it, at the absolute key key, with
// its initial values from [Form.WithFillUsing]. The state of any form around
// it is ignored.
func (f *Form) render(ctx context.Context, key string) (Node, error) {
	state, err := f.initialState(ctx, key)
	if err != nil {
		return Node{}, err
	}

	resolved, err := f.tree(ctx, key, state)
	if err != nil {
		return Node{}, err
	}

	children, err := resolved.renderRoots(ctx, state)
	if err != nil {
		return Node{}, err
	}

	submitLabel, err := f.submitLabel.resolve(ctx, state)
	if err != nil {
		return Node{}, err
	}

	return Node{Type: "form", Key: key, Props: formProps{State: flat(resolved, state), SubmitLabel: submitLabel}, Schema: children}, nil
}

// submittedAnyway reports whether the field at index, hidden or disabled as
// fieldResolved says, is submitted anyway: for each, whether it or a field
// around it, such as a repeater, opts in.
func (t *tree) submittedAnyway(ctx context.Context, index int, state FormState, fieldResolved ResolvedField) (bool, error) {
	hidden, disabled := !fieldResolved.hidden, !fieldResolved.disabled

	for _, at := range append([]int{index}, t.ancestors(index)...) {
		field := t.entries[at].field()
		if field == nil {
			continue
		}

		here := t.placeFor(ctx, at, state)

		var err error

		if !hidden {
			if hidden, err = field.submittedHidden.resolve(here, state); err != nil {
				return false, err
			}
		}

		if !disabled {
			if disabled, err = field.submittedDisabled.resolve(here, state); err != nil {
				return false, err
			}
		}

		if hidden && disabled {
			return true, nil
		}
	}

	return false, nil
}

// handleSubmit validates state and passes the values of the enabled, visible
// fields that are submitted, and of the hidden or disabled ones that opt in,
// nested by state path, to the submit handler, each after its
// WithSubmittedStateUsing callback, and each repeater's as a list of its
// items. It returns the validation messages by state path, or nil
// once the handler succeeded.
func (f *Form) handleSubmit(ctx context.Context, key string, state FormState) (map[string]string, error) {
	resolved, err := f.tree(ctx, key, state)
	if err != nil {
		return nil, err
	}

	values := FormState{}
	invalid := map[string]string{}

	var leftOut, skipped, repeaters []int

	inside := func(path string, outers []int) bool {
		return slices.ContainsFunc(outers, func(outer int) bool {
			return strings.HasPrefix(path, resolved.entries[outer].path+".")
		})
	}

	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		field := entry.field()

		// The fields inside a hidden or disabled repeater that isn't submitted
		// aren't either, even when they opt in, since it doesn't submit their
		// items.
		if inside(entry.path, skipped) {
			continue
		}

		here, err := resolved.contextFor(ctx, index, state)
		if err != nil {
			return nil, err
		}

		fieldResolved, err := field.resolve(here, state)
		if err != nil {
			return nil, err
		}

		if fieldResolved.disabled || fieldResolved.hidden {
			anyway, err := resolved.submittedAnyway(ctx, index, state, fieldResolved)
			if err != nil {
				return nil, err
			}

			if !anyway {
				if entry.itemSchema() != nil {
					skipped = append(skipped, index)
				}

				continue
			}
		}

		value := state.Get(entry.path)

		// A disabled path holds the value the server has for it, which the
		// user can't change, so there's nothing to validate. One a field that
		// isn't disabled shares holds the browser's value, which is.
		fromServer := false
		if fieldResolved.disabled {
			if fromServer, err = resolved.pathDisabled(ctx, entry.path, state); err != nil {
				return nil, err
			}
		}

		if !fromServer {
			message, err := field.validate(here, value, state, fieldResolved)
			if err != nil {
				return nil, err
			}

			if message != "" {
				invalid[entry.path] = message

				continue
			}
		}

		// The fields inside a repeater that isn't submitted aren't either.
		if inside(entry.path, leftOut) {
			continue
		}

		submitted, err := field.submitted.resolve(here, state)
		if err != nil {
			return nil, err
		}

		if !submitted {
			leftOut = append(leftOut, index)

			continue
		}

		if entry.itemSchema() != nil {
			values.Set(entry.path, skeleton(itemKeys(value)))
			repeaters = append(repeaters, index)

			continue
		}

		converted, err := field.toSubmitted(here, state, value)
		if err != nil {
			return nil, err
		}

		submittedValue, err := field.applySubmittedState(newContext(here, state), converted)
		if err != nil {
			return nil, err
		}

		values.Set(entry.path, submittedValue)
	}

	if len(invalid) > 0 {
		return invalid, nil
	}

	// Repeaters inside others become lists first, while the outer ones'
	// items still have their keys.
	for _, index := range slices.Backward(repeaters) {
		entry := &resolved.entries[index]
		items, _ := values.Get(entry.path).(Items)

		list := make([]any, 0, len(items))
		for _, item := range items {
			list = append(list, item.Values)
		}

		here, err := resolved.contextFor(ctx, index, state)
		if err != nil {
			return nil, err
		}

		submittedValue, err := entry.field().applySubmittedState(newContext(here, state), list)
		if err != nil {
			return nil, err
		}

		values.Set(entry.path, submittedValue)
	}

	if f.submit == nil {
		return nil, nil
	}

	// The handler's own validation errors show under the fields they name,
	// as the form's do.
	err = f.submit(newContext(ctx, values))

	if inputError, ok := errors.AsType[*web.InputError](err); ok && len(inputError.Fields) > 0 {
		for path, messages := range inputError.Fields.All() {
			if _, seen := invalid[path]; !seen && len(messages) > 0 {
				invalid[path] = messages[0]
			}
		}

		return invalid, nil
	}

	return nil, err
}

// call runs a method of the form, whose absolute key is key, or of a
// component inside it, for request, with the values the browser sent, and
// returns the response. ok is false when the form has no such component or
// method, or the component is hidden.
//
// A reading method, such as a select's search, may run alongside the form's
// other requests, so its changes to the values are dropped, and the response
// holds only its Result.
//
// The form's afterStateUpdated and submit, and the writing methods of the
// components inside it, such as a repeater's add, send the user's changes:
// the hooks of the fields in request.Updated run in order, then the writing
// method, then the hooks of the components around what changed, each once.
// The response holds the State they changed, by state path. The form renders
// again, as its Schema, or as Nodes by absolute key when everything that
// changed renders partially. submit then validates the values and returns
// Errors by state path, or runs the form's submit handler and returns Submitted
// with the form's state and schema as they load again. A disabled
// component's writing method, before or after the hooks, and the form's own
// methods when a component around the form disables it, fail with a 403.
func (f *Form) call(ctx context.Context, key string, request *methodRequest) (response methodResponse, ok bool, err error) {
	input := request.State

	state, err := f.submittedState(ctx, key, input, true)
	if err != nil {
		return response, true, err
	}

	resolved, err := f.tree(ctx, key, state)
	if err != nil {
		return response, true, err
	}

	isForm := request.Component == key

	var method *Method

	if isForm {
		if request.Method != afterStateUpdated && request.Method != submit {
			return response, false, nil
		}

		// A form inside a disabled component can't change, so it can't send
		// changes or save, which would pass its handler none of its fields.
		if disabledOutside, _ := ctx.Value(disabledKey{}).(bool); disabledOutside {
			return response, true, errDisabledComponent()
		}
	} else {
		index := resolved.indexOf(request.Component)
		if index < 0 {
			return response, false, nil
		}

		found, exists := resolved.entries[index].methods()[request.Method]
		if !exists {
			return response, false, nil
		}

		hidden, disabled, err := resolved.hiddenDisabled(ctx, index, state)
		if err != nil {
			return response, true, err
		}

		// A hidden component can't be used. Its changes still reach the
		// server through the form, whose runHooks skips its hook, as it does
		// a disabled one's.
		if hidden {
			return response, false, nil
		}

		if !found.writes {
			here, err := resolved.contextFor(ctx, index, copyState(state))
			if err != nil {
				return response, true, err
			}

			response.Result, err = found.call(here, request.Arguments)

			return response, true, err
		}

		if disabled {
			return response, true, errDisabledComponent()
		}

		method = &found
	}

	called := newContext(ctx, state)

	// A field changed more than once counts in the place of its last change.
	updated := lastChanges(resolved, request.Updated)

	if err := f.runHooks(called, key, updated, request.Old); err != nil {
		return response, true, err
	}

	bubbling := make([]change, 0, len(updated)+1)
	for _, path := range updated {
		bubbling = append(bubbling, change{path: path})
	}

	// Each changed field asks for its form, or only some keys, to render
	// again.
	var render rendering

	for _, path := range updated {
		for _, index := range resolved.fieldsAt(path) {
			keys, err := resolved.entries[index].field().rendersOnly(resolved.placeFor(called, index, called.State))
			if err != nil {
				return response, true, err
			}

			for position, name := range keys {
				keys[position] = relative(resolved.entries[index].keys, resolved.rootKeys, name)
			}

			render.add(keys)
		}
	}

	if method != nil {
		// The hooks may have changed the components, so the method's is
		// found again.
		after, err := f.tree(ctx, key, called.State)
		if err != nil {
			return response, true, err
		}

		index := after.indexOf(request.Component)
		if index < 0 {
			return response, false, nil
		}

		// The hooks may also have hidden or disabled it.
		hidden, disabled, err := after.hiddenDisabled(ctx, index, called.State)
		if err != nil {
			return response, true, err
		}

		if hidden {
			return response, false, nil
		}

		if disabled {
			return response, true, errDisabledComponent()
		}

		here, err := after.contextFor(called, index, called.State)
		if err != nil {
			return response, true, err
		}

		before := copyState(called.State)

		if response.Result, err = method.call(here, request.Arguments); err != nil {
			return response, true, err
		}

		// A method that changed nothing, such as deleting an item another
		// request already deleted, runs no hooks.
		if !reflect.DeepEqual(before, called.State) {
			bubbling = append(bubbling, change{component: request.Component})
		}

		// A field's method, such as a repeater's, changes only the field,
		// unless hooks change more.
		if after.entries[index].field() != nil && !after.hasHooks(index) {
			render.add([]string{request.Component})
		} else {
			render.add(nil)
		}
	}

	if err := f.runBubbled(called, key, bubbling); err != nil {
		return response, true, err
	}

	if err := f.complete(ctx, key, called.State); err != nil {
		return response, true, err
	}

	changes, err := f.changedState(ctx, key, input, state, called.State)
	if err != nil {
		return response, true, err
	}

	if len(changes) > 0 {
		response.State = changes
	}

	if isForm && request.Method == submit {
		after, err := f.tree(ctx, key, called.State)
		if err != nil {
			return response, true, err
		}

		// Disabled fields keep their values whatever the hooks set.
		submitted, err := f.submittedState(ctx, key, flat(after, called.State), false)
		if err != nil {
			return response, true, err
		}

		if response.Errors, err = f.handleSubmit(ctx, key, submitted); err != nil {
			return response, true, err
		}

		if response.Errors == nil {
			memoOf(ctx).forget()

			reloaded, err := f.initialState(ctx, key)
			if err != nil {
				return response, true, err
			}

			reloadedTree, err := f.tree(ctx, key, reloaded)
			if err != nil {
				return response, true, err
			}

			schema, err := reloadedTree.renderRoots(ctx, reloaded)
			if err != nil {
				return response, true, err
			}

			response.Submitted = &submittedForm{State: flat(reloadedTree, reloaded), Schema: schema}

			return response, true, nil
		}
	}

	if !render.any {
		return response, true, nil
	}

	// What the browser holds once it sets the changes.
	held := flat(resolved, state)
	maps.Copy(held, changes)

	rendered, err := f.submittedState(ctx, key, held, false)
	if err != nil {
		return response, true, err
	}

	renderedTree, err := f.tree(ctx, key, rendered)
	if err != nil {
		return response, true, err
	}

	// A component that the change removed renders with the whole form.
	if !render.form && !slices.ContainsFunc(render.keys, func(key string) bool { return renderedTree.indexOf(key) < 0 }) {
		response.Nodes, err = renderedTree.renderKeys(ctx, render.keys, rendered)
	} else {
		response.Schema, err = renderedTree.renderRoots(ctx, rendered)
	}

	return response, true, err
}

// rendering is what a request renders again of a form. Everything in the
// request that changes the form asks for the whole form, or only some keys,
// and the requests combine: one that asks for the whole form wins, and
// otherwise the keys add up.
type rendering struct {
	any  bool
	form bool
	keys []string
}

// add asks for keys to render again, or the whole form for nil.
func (r *rendering) add(keys []string) {
	r.any = true

	if keys == nil {
		r.form = true

		return
	}

	for _, key := range keys {
		if !slices.Contains(r.keys, key) {
			r.keys = append(r.keys, key)
		}
	}
}

// levels returns the levels of a form's absolute key key, which the keys
// inside it start from: one level, or none for a form without a key.
func levels(key string) []string {
	if key == "" {
		return nil
	}

	return []string{key}
}

// errDisabledComponent is the 403 for a writing method, or a form's change
// or submission, that a disabled component can't take.
func errDisabledComponent() error {
	return web.Errorf(http.StatusForbidden, "This component is disabled.")
}

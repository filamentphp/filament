package filament

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"reflect"
	"slices"
	"strconv"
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
	submitLabel string
	fill        func(ctx *Context) (any, error)
	submit      func(ctx *Context) error
}

// NewForm returns a form. key addresses it and, after it, the components
// inside it, such as `settings.city`. Its fields' state paths start again from
// the form, which holds their state.
func NewForm(key string) *Form {
	return &Form{key: key, submitLabel: "Save"}
}

// WithSchema sets the fields and other components inside the form.
func (f *Form) WithSchema(components ...Component) *Form {
	f.schema = slices.Clone(components)

	return f
}

// WithSubmitLabel sets the label of the submit button.
func (f *Form) WithSubmitLabel(label string) *Form {
	f.submitLabel = label

	return f
}

// WithFill loads the form's initial values each time the page renders, such
// as a record's attributes. fill returns a value that encodes to a JSON
// object, or nil; fields without a value there use their defaults. Each field
// converts its value to the type the frontend sends, so a select's numbers,
// such as integer IDs, become text.
func (f *Form) WithFill(fill func(ctx *Context) (any, error)) *Form {
	f.fill = fill

	return f
}

// WithSubmit handles a valid submission. ctx.State holds the values of the
// form's enabled, visible fields that are saved, nested by state path, each
// after its WithDehydrateStateUsing callback, and each repeater's as a list
// of its items; [FormState.Decode] copies them into a struct. The form then shows the values that
// [Form.WithFill] loads. An error that submit returns reaches
// web.Fail unchanged, so a web.Errorf error sets the response's status,
// except a *web.InputError, whose messages show under the fields whose state
// paths it names, as validation messages do.
func (f *Form) WithSubmit(submit func(ctx *Context) error) *Form {
	f.submit = submit

	return f
}

// Node returns the form without its values, which come from [Form.WithFill]
// when its page renders it.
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

	return Node{Type: "form", Key: f.key, Props: formProps{State: state, SubmitLabel: f.submitLabel}, Schema: nodes(f.schema)}
}

// formProps are the props of a form, as `FormProps` in `ui/core/contract.ts`
// types them.
type formProps struct {
	State       map[string]any `json:"state"`
	SubmitLabel string         `json:"submitLabel"`
}

// resolveLimit is how many times a form's components may be resolved again
// as their values fill in.
const resolveLimit = 32

// tree returns the form's components resolved for state, the values of the
// form whose absolute key is key. Two components with the same key, which
// only a [DynamicContainer] can make once the app started, fail the request.
func (f *Form) tree(ctx context.Context, key string, state FormState) (*tree, error) {
	if resolved := memoOf(ctx).tree(key, state); resolved != nil {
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

func (f *Form) unstable(key string) error {
	return fmt.Errorf("filament: the components of the form %q kept changing as their values filled in", key)
}

// fillMissing gives each field of the form that has no value in values the
// one source returns for it, or its default, until the fields that appear
// for the new values have one too. It returns the form's components for the
// final values.
func (f *Form) fillMissing(ctx context.Context, key string, values FormState, source func(field field, path string) (any, bool)) (*tree, error) {
	for range resolveLimit {
		resolved, err := f.tree(ctx, key, values)
		if err != nil {
			return nil, err
		}

		changed := false

		for _, index := range resolved.fields() {
			entry := &resolved.entries[index]
			if _, ok := getPath(values, entry.path); ok {
				continue
			}

			value, ok := source(entry.field(), entry.path)
			if !ok {
				value = entry.field().defaultValue()
			}

			values.Set(entry.path, value)
			changed = true
		}

		if !changed {
			return resolved, nil
		}
	}

	return nil, f.unstable(key)
}

// collect returns the values in from of the fields of resolved, without
// those of fields no longer there.
func collect(resolved *tree, from FormState) FormState {
	values := FormState{}

	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		value, _ := getPath(from, entry.path)

		if entry.itemSchema() != nil {
			value = skeleton(itemKeys(value))
		}

		values.Set(entry.path, value)
	}

	return values
}

// initialState returns each field's default, replaced by any filled value. A
// repeater filled with a list gets the keys `0`, `1` and so on, so its items
// have the same keys each time the form fills.
func (f *Form) initialState(ctx context.Context, key string) (FormState, error) {
	filled, err := f.filledValues(ctx)
	if err != nil {
		return nil, err
	}

	values := FormState{}

	resolved, err := f.fillMissing(ctx, key, values, func(field field, path string) (any, bool) {
		value, ok := getPath(filled, path)
		if !ok {
			return nil, false
		}

		if _, isRepeater := field.(itemSchemer); !isRepeater {
			return field.hydrate(value), true
		}

		// The items' fields find their values under the keys given here.
		items := keyedItems(value)
		setPath(filled, path, items)

		return items, true
	})
	if err != nil {
		return nil, err
	}

	return collect(resolved, values), nil
}

// keyedItems returns a repeater's filled value as items: a list gets the
// keys `0`, `1` and so on, and an object keeps its keys, in sorted order, as
// a map has none. An item that isn't an object is empty.
func keyedItems(value any) Items {
	item := func(value any) map[string]any {
		values, _ := value.(map[string]any)
		if values == nil {
			values = map[string]any{}
		}

		return values
	}

	switch value := value.(type) {
	case []any:
		items := make(Items, 0, len(value))
		for index, values := range value {
			items = append(items, Item{Key: strconv.Itoa(index), Values: item(values)})
		}

		return items
	case map[string]any:
		items := make(Items, 0, len(value))
		for _, key := range slices.Sorted(maps.Keys(value)) {
			items = append(items, Item{Key: key, Values: item(value[key])})
		}

		return items
	}

	return Items{}
}

// submittedState returns the values that validation and callbacks see for a
// request: each field's value in input, which is keyed by state path as the
// browser holds it, or its default, and each disabled field's initial
// value, since the user can't change it. Keys that aren't the fields' are
// dropped. Which fields there are, and which are disabled, is worked out
// from these values, so this repeats until they settle.
func (f *Form) submittedState(ctx context.Context, key string, input map[string]any) (FormState, error) {
	values := FormState{}
	disabled := map[string]bool{}

	var initial FormState

	for range resolveLimit {
		resolved, err := f.fillMissing(ctx, key, values, func(field field, path string) (any, bool) {
			value, ok := input[path]
			if !ok {
				return nil, false
			}

			// A repeater's item keys become the items its fields' values
			// nest under.
			if _, isRepeater := field.(itemSchemer); isRepeater {
				return field.hydrate(value), true
			}

			return value, true
		})
		if err != nil {
			return nil, err
		}

		var newly []string

		for _, index := range resolved.fields() {
			path := resolved.entries[index].path
			if disabled[path] || slices.Contains(newly, path) {
				continue
			}

			isDisabled, err := resolved.pathDisabled(path, ctx, values)
			if err != nil {
				return nil, err
			}

			if isDisabled {
				newly = append(newly, path)
			}
		}

		// The fields inside a disabled repeater reset with it, and the next
		// pass finds those of its initial items.
		outer := slices.Clone(newly)
		newly = slices.DeleteFunc(newly, func(path string) bool {
			return slices.ContainsFunc(outer, func(outer string) bool { return strings.HasPrefix(path, outer+".") })
		})

		if len(newly) == 0 {
			return collect(resolved, values), nil
		}

		if initial == nil {
			if initial, err = f.filled(ctx, key); err != nil {
				return nil, err
			}
		}

		for _, path := range newly {
			// A field that wasn't there when the form filled, such as one in
			// an item the user added, starts with its default.
			value, ok := getPath(initial, path)
			if !ok {
				if fields := resolved.fieldsAt(path); len(fields) > 0 {
					value = resolved.entries[fields[0]].field().defaultValue()
				}
			}

			values.Set(path, cloneValue(value))
			disabled[path] = true
		}
	}

	return nil, f.unstable(key)
}

// filled returns the form's initial values, as [Form.initialState] returns
// them, which a request loads once, however many times it needs them, as
// filling them may query the database.
func (f *Form) filled(ctx context.Context, key string) (FormState, error) {
	if values, ok := memoOf(ctx).fill(key); ok {
		return values, nil
	}

	values, err := f.initialState(ctx, key)
	if err != nil {
		return nil, err
	}

	memoOf(ctx).keepFill(key, values)

	return values, nil
}

// complete gives each field without a value in state its default, such as
// those of a repeater's new item, or of fields that a [DynamicContainer]
// returns for the new values.
func (f *Form) complete(ctx context.Context, key string, state FormState) error {
	_, err := f.fillMissing(ctx, key, state, func(field, string) (any, bool) { return nil, false })

	return err
}

// runHooks runs the after-state-updated hooks of the fields at the state
// paths in updated, in the order of their last change, each with ctx and so
// with the values the ones before it set, and with its field's value in old
// as ctx.Old. Hooks of fields that are disabled or hidden for the current
// values, or that aren't in the form, are skipped. It returns the components
// around those fields that have hooks, which run once these did, with
// [Form.runBubbled].
func (f *Form) runHooks(ctx *Context, key string, updated []string, old map[string]any) ([]bubbledHook, error) {
	var bubbled []bubbledHook

	for position, path := range updated {
		// A field changed more than once runs once, in the place of its last
		// change.
		if slices.Contains(updated[position+1:], path) {
			continue
		}

		// The hooks before may have changed which fields there are.
		resolved, err := f.tree(ctx, key, ctx.State)
		if err != nil {
			return nil, err
		}

		// Fields that share the state path each run their own hook.
		for _, index := range resolved.fieldsAt(path) {
			hidden, disabled, err := resolved.hiddenDisabled(index, ctx, ctx.State)
			if err != nil {
				return nil, err
			}

			if hidden || disabled {
				continue
			}

			field := resolved.entries[index].field()

			if hook := field.afterStateUpdatedHook(); hook != nil {
				here, err := resolved.contextFor(index, ctx, ctx.State)
				if err != nil {
					return nil, err
				}

				// Without an old value, a hook gets nil, even for a multiple
				// select.
				if value := old[path]; value != nil {
					here.Old = field.hydrate(value)
				}

				if err := hook(here); err != nil {
					return nil, err
				}
			}

			bubbled = bubble(resolved, resolved.ancestors(index), bubbled)
		}
	}

	return bubbled, nil
}

// bubbledHook is a component whose hook runs once the hooks of the fields
// inside it did: where it was, and its key and type, which tell whether the
// component there is still the same one.
type bubbledHook struct {
	location string
	key      string
	kind     string
	// props are a layout component's props, such as a section's heading, as
	// JSON.
	props string
}

// bubbledOf returns the identity of the entry's component.
func bubbledOf(entry *entry) bubbledHook {
	found := bubbledHook{location: entry.location, key: entry.key, kind: entry.kind()}

	switch entry.component.(type) {
	case nil, field, *Form, Renderer:
	default:
		if props, err := json.Marshal(entry.component.Node().Props); err == nil {
			found.props = string(props)
		}
	}

	return found
}

// bubble adds the components among indexes that have hooks to bubbled, once
// each, and returns it.
func bubble(resolved *tree, indexes []int, bubbled []bubbledHook) []bubbledHook {
	for _, index := range indexes {
		entry := &resolved.entries[index]
		if found := bubbledOf(entry); entry.hook() != nil && !slices.Contains(bubbled, found) {
			bubbled = append(bubbled, found)
		}
	}

	return bubbled
}

// runBubbled runs the hooks of the bubbled components once each, those
// deepest inside the form first, skipping those no longer in the form,
// hidden or disabled. A component that an earlier hook replaced, such as by
// changing what a [DynamicContainer] returns, is no longer there, even in the
// same place.
func (f *Form) runBubbled(ctx *Context, key string, bubbled []bubbledHook) error {
	slices.SortStableFunc(bubbled, func(left, right bubbledHook) int {
		return strings.Count(right.location, "/") - strings.Count(left.location, "/")
	})

	for _, found := range bubbled {
		resolved, err := f.tree(ctx, key, ctx.State)
		if err != nil {
			return err
		}

		index := slices.IndexFunc(resolved.entries, func(entry entry) bool { return bubbledOf(&entry) == found })
		if index < 0 {
			continue
		}

		hook := resolved.entries[index].hook()
		if hook == nil {
			continue
		}

		hidden, disabled, err := resolved.hiddenDisabled(index, ctx, ctx.State)
		if err != nil {
			return err
		}

		if hidden || disabled {
			continue
		}

		here, err := resolved.contextFor(index, ctx, ctx.State)
		if err != nil {
			return err
		}

		if err := hook(here); err != nil {
			return err
		}
	}

	return nil
}

// normalize returns value as JSON decodes it, with numbers as `json.Number`,
// so a number a hook sets compares with the text the browser sends. Items
// stay as they are, in order.
func normalize(value any) (any, error) {
	if _, isItems := value.(Items); isItems {
		return value, nil
	}

	wrapped, err := jsonValues(map[string]any{"value": value})
	if err != nil {
		return nil, err
	}

	return wrapped["value"], nil
}

// changedState returns the values in after that the browser should set, by
// state path: those of the form's fields that differ from what it sent in
// input and aren't disabled for after, and those it has none for, a disabled
// one's as before holds it, in the type the frontend sends, as filled values
// are, and a repeater's as its item keys. The user can't change a disabled
// field, so neither can a hook.
func (f *Form) changedState(ctx context.Context, key string, input map[string]any, before, after FormState) (FormState, error) {
	resolved, err := f.tree(ctx, key, after)
	if err != nil {
		return nil, err
	}

	changes := FormState{}

	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		field := entry.field()

		isDisabled, err := resolved.pathDisabled(entry.path, ctx, after)
		if err != nil {
			return nil, err
		}

		// The user can't change a disabled field, so neither can a hook: its
		// value only reaches the browser when it doesn't have one, as the
		// request left it.
		value := after.Get(entry.path)
		if previous, ok := getPath(before, entry.path); ok && isDisabled {
			value = previous
		}

		if value, err = normalize(value); err != nil {
			return nil, fmt.Errorf("filament: the values a method of the form %q changed: %w", key, err)
		}

		value = field.flat(field.hydrate(value))

		sent, wasSent := input[entry.path]
		if wasSent {
			if sent, err = normalize(sent); err != nil {
				return nil, err
			}

			if reflect.DeepEqual(field.flat(field.hydrate(sent)), value) || isDisabled {
				continue
			}
		}

		changes[entry.path] = value
	}

	return changes, nil
}

// flat returns the form's values as the browser holds them: each field's, by
// state path, and a repeater's as its item keys in order.
func flat(resolved *tree, state FormState) map[string]any {
	values := map[string]any{}

	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		values[entry.path] = entry.field().flat(state.Get(entry.path))
	}

	return values
}

// render returns the form as its page sends it, at the absolute key key,
// with its initial values from [Form.WithFill]. The state of any form around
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

	return Node{Type: "form", Key: key, Props: formProps{State: flat(resolved, state), SubmitLabel: f.submitLabel}, Schema: children}, nil
}

// handleSubmit validates state and passes the values of the enabled, visible
// fields that are saved, nested by state path, to the submit handler, each
// after its WithDehydrateStateUsing callback, and each repeater's as a list
// of its items. It returns the validation messages by state path, or nil
// once the handler ran.
func (f *Form) handleSubmit(ctx context.Context, key string, state FormState) (map[string]string, error) {
	resolved, err := f.tree(ctx, key, state)
	if err != nil {
		return nil, err
	}

	values := FormState{}
	invalid := map[string]string{}

	var leftOut, repeaters []int

	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		field := entry.field()

		here, err := resolved.contextFor(index, ctx, state)
		if err != nil {
			return nil, err
		}

		fieldResolved, err := field.resolve(here, state)
		if err != nil {
			return nil, err
		}

		if fieldResolved.disabled || fieldResolved.hidden {
			continue
		}

		value := state.Get(entry.path)

		message, err := field.validate(here, value, state, fieldResolved)
		if err != nil {
			return nil, err
		}

		if message != "" {
			invalid[entry.path] = message

			continue
		}

		// The fields inside a repeater that isn't saved aren't either.
		if slices.ContainsFunc(leftOut, func(outer int) bool {
			return strings.HasPrefix(entry.path, resolved.entries[outer].path+".")
		}) {
			continue
		}

		saved, err := field.isSaved(here, state)
		if err != nil {
			return nil, err
		}

		if !saved {
			leftOut = append(leftOut, index)

			continue
		}

		if entry.itemSchema() != nil {
			values.Set(entry.path, skeleton(itemKeys(value)))
			repeaters = append(repeaters, index)

			continue
		}

		dehydrated, err := field.dehydrateUsing(newContext(here, state), field.dehydrate(value))
		if err != nil {
			return nil, err
		}

		values.Set(entry.path, dehydrated)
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

		here, err := resolved.contextFor(index, ctx, state)
		if err != nil {
			return nil, err
		}

		dehydrated, err := entry.field().dehydrateUsing(newContext(here, state), list)
		if err != nil {
			return nil, err
		}

		values.Set(entry.path, dehydrated)
	}

	if f.submit == nil {
		return nil, nil
	}

	// The handler's own validation errors show under the fields they name,
	// as the form's do.
	err = f.submit(newContext(ctx, values))

	var inputError *web.InputError
	if errors.As(err, &inputError) && len(inputError.Fields) > 0 {
		for path, messages := range inputError.Fields.All() {
			if _, seen := invalid[path]; !seen && len(messages) > 0 {
				invalid[path] = messages[0]
			}
		}

		return invalid, nil
	}

	return nil, err
}

// filledValues returns the values that [Form.WithFill] loads, with numbers
// as `json.Number`, so large IDs keep their digits.
func (f *Form) filledValues(ctx context.Context) (map[string]any, error) {
	if f.fill == nil {
		return nil, nil
	}

	value, err := f.fill(newContext(ctx, nil))
	if err != nil {
		return nil, err
	}

	values, err := jsonValues(value)
	if errors.Is(err, errNotAnObject) {
		return nil, fmt.Errorf("filament: the values of the form %q aren't a JSON object", f.key)
	}

	if err != nil {
		return nil, fmt.Errorf("filament: encoding the values of the form %q: %w", f.key, err)
	}

	return values, nil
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
// Errors by state path, or runs the form's submit handler and returns Saved
// with the form's values and schema as they load again. A disabled
// component's writing method fails with a 403.
func (f *Form) call(ctx context.Context, key string, request *methodRequest) (response methodResponse, ok bool, err error) {
	input := request.State

	state, err := f.submittedState(ctx, key, input)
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
	} else {
		index := resolved.indexOf(request.Component)
		if index < 0 {
			return response, false, nil
		}

		found, exists := resolved.entries[index].methods()[request.Method]
		if !exists {
			return response, false, nil
		}

		hidden, disabled, err := resolved.hiddenDisabled(index, ctx, state)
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
			here, err := resolved.contextFor(index, ctx, copyState(state))
			if err != nil {
				return response, true, err
			}

			response.Result, err = found.call(here, request.Arguments)

			return response, true, err
		}

		if disabled {
			return response, true, web.Errorf(http.StatusForbidden, "This component is disabled.")
		}

		method = &found
	}

	called := newContext(ctx, state)

	bubbled, err := f.runHooks(called, key, request.Updated, request.Old)
	if err != nil {
		return response, true, err
	}

	// Each changed field asks for its form, or only some keys, to render
	// again.
	var render rendering

	for _, path := range request.Updated {
		for _, index := range resolved.fieldsAt(path) {
			keys := resolved.entries[index].field().partialRender()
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

		here, err := after.contextFor(index, called, called.State)
		if err != nil {
			return response, true, err
		}

		if response.Result, err = method.call(here, request.Arguments); err != nil {
			return response, true, err
		}

		bubbled = bubble(after, append([]int{index}, after.ancestors(index)...), bubbled)

		// A field's method, such as a repeater's, changes only the field,
		// unless hooks change more.
		if after.entries[index].field() != nil && !after.hasHooks(index) {
			render.add([]string{request.Component})
		} else {
			render.add(nil)
		}
	}

	if err := f.runBubbled(called, key, bubbled); err != nil {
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
		submitted, err := f.submittedState(ctx, key, flat(after, called.State))
		if err != nil {
			return response, true, err
		}

		if response.Errors, err = f.handleSubmit(ctx, key, submitted); err != nil {
			return response, true, err
		}

		if response.Errors == nil {
			memoOf(ctx).forget()

			saved, err := f.initialState(ctx, key)
			if err != nil {
				return response, true, err
			}

			savedTree, err := f.tree(ctx, key, saved)
			if err != nil {
				return response, true, err
			}

			schema, err := savedTree.renderRoots(ctx, saved)
			if err != nil {
				return response, true, err
			}

			response.Saved = &savedForm{State: flat(savedTree, saved), Schema: schema}

			return response, true, nil
		}
	}

	if !render.any {
		return response, true, nil
	}

	// What the browser holds once it sets the changes.
	held := flat(resolved, state)
	maps.Copy(held, changes)

	rendered, err := f.submittedState(ctx, key, held)
	if err != nil {
		return response, true, err
	}

	renderedTree, err := f.tree(ctx, key, rendered)
	if err != nil {
		return response, true, err
	}

	// A component that the change removed renders with the whole form.
	if !render.form && !slices.ContainsFunc(render.keys, func(key string) bool { return renderedTree.indexOf(key) < 0 }) {
		response.Nodes, err = renderedTree.renderKeys(render.keys, ctx, rendered)
	} else {
		response.Schema, err = renderedTree.renderRoots(ctx, rendered)
	}

	return response, true, err
}

// levels returns the levels of a form's absolute key key, which the keys
// inside it start from: one level, or none for a form without a key.
func levels(key string) []string {
	if key == "" {
		return nil
	}

	return []string{key}
}

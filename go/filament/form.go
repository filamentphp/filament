package filament

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"reflect"
	"slices"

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

	for _, placed := range place(f.schema, "", "", f, "") {
		if field, ok := placed.component.(field); ok && placed.form == f {
			field.place(placed.statePath, placed.key)
		}
	}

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
// form's enabled, visible fields, nested by state path; [FormState.Decode]
// copies them into a struct. The form then shows the values that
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
	return Node{Type: "form", Key: f.key, Props: f.props(FormState{}), Schema: nodes(f.schema)}
}

// render returns the form as its page sends it, at the absolute key key, with
// its initial values from [Form.WithFill]. The state of any form around it is
// ignored.
func (f *Form) render(ctx context.Context, key string) (Node, error) {
	state, err := f.initialState(ctx)
	if err != nil {
		return Node{}, err
	}

	children, err := renderAll(ctx, f.schema, state, key)
	if err != nil {
		return Node{}, err
	}

	return Node{Type: "form", Key: key, Props: f.props(state), Schema: children}, nil
}

// formProps are the props of a form, as `FormProps` in `ui/core/contract.ts`
// types them.
type formProps struct {
	State       map[string]any `json:"state"`
	SubmitLabel string         `json:"submitLabel"`
}

func (f *Form) props(state FormState) formProps {
	return formProps{State: f.flat(state), SubmitLabel: f.submitLabel}
}

// flat returns the form's values as the browser holds them: each field's, by
// state path.
func (f *Form) flat(state FormState) map[string]any {
	values := map[string]any{}

	for _, field := range f.fields() {
		values[field.statePath()] = state.Get(field.statePath())
	}

	return values
}

func (f *Form) fields() []field {
	var fields []field

	var collect func(components []Component)
	collect = func(components []Component) {
		for _, component := range components {
			switch component := component.(type) {
			case field:
				fields = append(fields, component)
			case Container:
				collect(component.Components())
			}
		}
	}
	collect(f.schema)

	return fields
}

// initialState returns each field's default, replaced by any filled value.
func (f *Form) initialState(ctx context.Context) (FormState, error) {
	filled, err := f.filledValues(ctx)
	if err != nil {
		return nil, err
	}

	state := FormState{}

	for _, field := range f.fields() {
		if value, ok := getPath(filled, field.statePath()); ok {
			state.Set(field.statePath(), field.hydrate(value))
		} else {
			state.Set(field.statePath(), field.defaultValue())
		}
	}

	return state, nil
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

// submittedState returns the values that validation and callbacks see for a
// submission: each enabled field's submitted value or default, and each
// disabled field's initial value, since the user can't change it. input is
// keyed by state path, as the browser sends it, and keys that aren't fields'
// are dropped. Whether a field is disabled is worked out from the submitted
// values.
func (f *Form) submittedState(ctx context.Context, input map[string]any) (FormState, error) {
	fields := f.fields()
	state := FormState{}

	for _, field := range fields {
		if value, ok := input[field.statePath()]; ok {
			state.Set(field.statePath(), value)
		} else {
			state.Set(field.statePath(), field.defaultValue())
		}
	}

	var (
		disabled []string
		initial  FormState
	)

	// Resetting a disabled field can disable another, whose callback read
	// the value the browser sent, so this repeats until no more fields are
	// disabled.
	for {
		var newly []string

		for _, field := range fields {
			path := field.statePath()
			if slices.Contains(disabled, path) || slices.Contains(newly, path) {
				continue
			}

			isDisabled, err := f.pathDisabled(ctx, path, state)
			if err != nil {
				return nil, err
			}

			if isDisabled {
				newly = append(newly, path)
			}
		}

		if len(newly) == 0 {
			return state, nil
		}

		if initial == nil {
			var err error
			if initial, err = f.initialState(ctx); err != nil {
				return nil, err
			}
		}

		for _, path := range newly {
			state.Set(path, initial.Get(path))
		}

		disabled = append(disabled, newly...)
	}
}

// changedState returns the values in after that the browser should set, by
// state path: those of the form's fields that differ from before and aren't
// disabled for after, converted to the type the frontend sends, as filled
// values are. The user can't change a disabled field, so neither can a hook.
func (f *Form) changedState(ctx context.Context, before, after FormState) (FormState, error) {
	beforeValues, err := jsonValues(before)
	if err != nil {
		return nil, fmt.Errorf("filament: the values of the form %q: %w", f.key, err)
	}

	afterValues, err := jsonValues(after)
	if err != nil {
		return nil, fmt.Errorf("filament: the values a method of the form %q changed: %w", f.key, err)
	}

	changes := FormState{}

	for _, field := range f.fields() {
		path := field.statePath()

		value, ok := getPath(afterValues, path)
		if !ok {
			continue
		}

		previous, _ := getPath(beforeValues, path)
		if value = field.hydrate(value); reflect.DeepEqual(value, field.hydrate(previous)) {
			continue
		}

		isDisabled, err := f.pathDisabled(ctx, path, after)
		if err != nil {
			return nil, err
		}

		if !isDisabled {
			changes[path] = value
		}
	}

	return changes, nil
}

// runHooks runs the after-state-updated hooks of the fields whose state
// paths are in updated, in the order of their last change, each with ctx and so with the
// values the ones before it set, and with its field's value in old as
// ctx.Old. Hooks of fields that are disabled or hidden for the current
// values, or that aren't in the form, are skipped.
func (f *Form) runHooks(ctx *Context, updated []string, old map[string]any) error {
	defer func() { ctx.Old = nil }()

	fields := f.fields()

	for index, path := range updated {
		// A field changed more than once runs once, in the place of its last
		// change.
		if slices.Contains(updated[index+1:], path) {
			continue
		}

		// Fields that share the state path each run their own hook.
		for _, field := range fields {
			if field.statePath() != path || field.afterStateUpdatedHook() == nil {
				continue
			}

			resolved, err := field.resolve(ctx, ctx.State)
			if err != nil {
				return err
			}

			if resolved.disabled || resolved.hidden {
				continue
			}

			// Without an old value, a hook gets nil, even for a multiple
			// select.
			ctx.Old = nil
			if value := old[path]; value != nil {
				ctx.Old = field.hydrate(value)
			}

			if err := field.afterStateUpdatedHook()(ctx); err != nil {
				return err
			}
		}
	}

	return nil
}

// pathDisabled reports whether the user can't change the value at the state
// path path for state: whether every field there that's shown is disabled,
// or every field there when none is. Fields share a state path when only one
// of them shows at a time.
func (f *Form) pathDisabled(ctx context.Context, path string, state FormState) (bool, error) {
	var all, shown []bool

	fields := f.fieldsAt(path)

	for _, field := range fields {
		disabled, err := field.isDisabled(ctx, state)
		if err != nil {
			return false, err
		}

		all = append(all, disabled)

		// A field alone at its path is disabled or not, whether it shows.
		if len(fields) == 1 {
			break
		}

		hidden, err := field.isHidden(ctx, state)
		if err != nil {
			return false, err
		}

		if !hidden {
			shown = append(shown, disabled)
		}
	}

	if len(shown) > 0 {
		all = shown
	}

	return len(all) > 0 && !slices.Contains(all, false), nil
}

// fieldsAt returns the form's fields at the state path path.
func (f *Form) fieldsAt(path string) []field {
	var fields []field

	for _, field := range f.fields() {
		if field.statePath() == path {
			fields = append(fields, field)
		}
	}

	return fields
}

// keys returns the keys of the components inside the form, relative to it,
// such as `city` or `address.city`.
func (f *Form) keys() []string {
	var keys []string

	for _, placed := range place(f.schema, "", "", f, "") {
		if placed.form == f && placed.key != "" {
			keys = append(keys, placed.key)
		}
	}

	return keys
}

// handleSubmit validates state and passes the values of the enabled, visible
// fields, nested by state path, to the submit handler. It returns the
// validation messages by state path, or nil once the handler ran.
func (f *Form) handleSubmit(ctx context.Context, state FormState) (map[string]string, error) {
	values := FormState{}
	invalid := map[string]string{}

	for _, field := range f.fields() {
		resolved, err := field.resolve(ctx, state)
		if err != nil {
			return nil, err
		}

		if resolved.disabled || resolved.hidden {
			continue
		}

		value := state.Get(field.statePath())

		message, err := field.validate(ctx, value, state, resolved)
		if err != nil {
			return nil, err
		}

		if message != "" {
			invalid[field.statePath()] = message
		} else {
			values.Set(field.statePath(), field.dehydrate(value))
		}
	}

	if len(invalid) > 0 {
		return invalid, nil
	}

	if f.submit == nil {
		return nil, nil
	}

	// The handler's own validation errors show under the fields they name,
	// as the form's do.
	err := f.submit(newContext(ctx, values))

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

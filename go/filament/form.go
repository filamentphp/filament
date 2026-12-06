package filament

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"reflect"
	"slices"

	"go.laravel.com/validation"
)

// Form is a form in a page's schema. Its panel serves a route that validates
// the fields' values and passes them to the [Form.WithSubmit] handler.
type Form struct {
	key         string
	schema      []Component
	submitLabel string
	fill        func(ctx *Context) (any, error)
	submit      func(ctx *Context) error
}

// NewForm returns a form. key tells the page's forms apart in their URLs, and
// addresses the methods of the components inside it, such as `settings.city`.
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
// form's enabled, visible fields; [FormState.Decode] copies them into a struct. The page then
// reloads with the form's values. An error that submit returns reaches
// web.Fail unchanged, so a web.Errorf error sets the response's status, and
// a *web.InputError shows its messages under the fields it names.
func (f *Form) WithSubmit(submit func(ctx *Context) error) *Form {
	f.submit = submit

	return f
}

// Node returns the form without its routes or values, so its action is
// empty: it isn't the form a page renders, which comes from
// [Form.Render].
func (f *Form) Node() Node {
	return Node{Type: "form", Props: f.props("", FormState{}), Schema: nodes(f.schema)}
}

// pageURLKey is the context key of the URL of the page that is rendering.
type pageURLKey struct{}

// Render returns the form as its page sends it, with the URLs of its routes
// and its initial values from [Form.WithFill]. The state of any form around
// it is ignored.
func (f *Form) Render(ctx *Context) (Node, error) {
	pageURL, _ := ctx.Value(pageURLKey{}).(string)

	state, err := f.initialState(ctx)
	if err != nil {
		return Node{}, err
	}

	children, err := renderAll(ctx, f.schema, state)
	if err != nil {
		return Node{}, err
	}

	return Node{Type: "form", Props: f.props(pageURL, state), Schema: children}, nil
}

func formURL(pageURL, key string) string {
	return pageURL + "/forms/" + key
}

// formProps are the props of a form, as `FormProps` in `ui/core/contract.ts`
// types them.
type formProps struct {
	Action      string    `json:"action"`
	SchemaKey   string    `json:"schemaKey"`
	State       FormState `json:"state"`
	SubmitLabel string    `json:"submitLabel"`
}

// props returns the form's props on the page at pageURL, or without its
// routes when pageURL is empty.
func (f *Form) props(pageURL string, state FormState) formProps {
	props := formProps{SchemaKey: f.key, State: state, SubmitLabel: f.submitLabel}
	if pageURL != "" {
		props.Action = formURL(pageURL, f.key)
	}

	return props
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
		if value, ok := filled[field.fieldName()]; ok {
			state[field.fieldName()] = field.hydrate(value)
		} else {
			state[field.fieldName()] = field.defaultValue()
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
// disabled field's initial value, since the user can't change it. Keys that
// aren't fields are dropped. Whether a field is disabled is worked out from
// the submitted values.
func (f *Form) submittedState(ctx context.Context, input map[string]any) (FormState, error) {
	fields := f.fields()
	state := FormState{}

	for _, field := range fields {
		name := field.fieldName()

		if value, ok := input[name]; ok {
			state[name] = value
		} else {
			state[name] = field.defaultValue()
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
			if slices.Contains(disabled, field.fieldName()) {
				continue
			}

			isDisabled, err := field.isDisabled(ctx, state)
			if err != nil {
				return nil, err
			}

			if isDisabled {
				newly = append(newly, field.fieldName())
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

		for _, name := range newly {
			state[name] = initial[name]
		}

		disabled = append(disabled, newly...)
	}
}

// changedState returns the values in after that the browser should set:
// those of the form's fields that differ from before and aren't disabled for
// after, whose value submitting keeps, converted to the type the frontend sends, as filled values are. The
// user can't change a disabled field, so neither can a method.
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
		name := field.fieldName()

		value, ok := afterValues[name]
		if !ok {
			continue
		}

		if value = field.hydrate(value); reflect.DeepEqual(value, field.hydrate(beforeValues[name])) {
			continue
		}

		isDisabled, err := field.isDisabled(ctx, after)
		if err != nil {
			return nil, err
		}

		if !isDisabled {
			changes[name] = value
		}
	}

	return changes, nil
}

// runHooks runs the after-state-updated hooks of the fields named in
// updated, in the order of their last change, each with ctx and so with the
// values the ones before it set, and with its field's value in old as
// ctx.Old. Hooks of fields that are disabled or hidden for the current
// values, or that aren't in the form, are skipped.
func (f *Form) runHooks(ctx *Context, updated []string, old map[string]any) error {
	defer func() { ctx.Old = nil }()

	fields := f.fields()

	for index, name := range updated {
		// A field changed more than once runs once, in the place of its last
		// change.
		if slices.Contains(updated[index+1:], name) {
			continue
		}

		fieldIndex := slices.IndexFunc(fields, func(field field) bool { return field.fieldName() == name })
		if fieldIndex < 0 {
			continue
		}

		hook := fields[fieldIndex].afterStateUpdatedHook()
		if hook == nil {
			continue
		}

		resolved, err := fields[fieldIndex].resolve(ctx, ctx.State)
		if err != nil {
			return err
		}

		if resolved.disabled || resolved.hidden {
			continue
		}

		// Without an old value, a hook gets nil, even for a multiple select.
		ctx.Old = nil
		if value := old[name]; value != nil {
			ctx.Old = fields[fieldIndex].hydrate(value)
		}

		if err := hook(ctx); err != nil {
			return err
		}
	}

	return nil
}

// field returns the form's field name, or nil.
func (f *Form) field(name string) field {
	for _, field := range f.fields() {
		if field.fieldName() == name {
			return field
		}
	}

	return nil
}

// keys returns the keys of the components inside the form: its fields' names
// and [Callable] components' keys.
func (f *Form) keys() []string {
	var keys []string

	var collect func(components []Component)
	collect = func(components []Component) {
		for _, component := range components {
			if key, _ := methodsOf(component); key != "" {
				keys = append(keys, key)
			}

			if container, ok := component.(Container); ok {
				collect(container.Components())
			}
		}
	}
	collect(f.schema)

	return keys
}

// handleSubmit validates submitted values and passes the values of the
// enabled, visible fields to the submit handler. It returns the validation
// errors, if any.
func (f *Form) handleSubmit(ctx context.Context, input map[string]any) (validation.Errors, error) {
	state, err := f.submittedState(ctx, input)
	if err != nil {
		return nil, err
	}

	values := FormState{}

	var invalid validation.Errors

	for _, field := range f.fields() {
		resolved, err := field.resolve(ctx, state)
		if err != nil {
			return nil, err
		}

		if resolved.disabled || resolved.hidden {
			continue
		}

		value := state[field.fieldName()]

		message, err := field.validate(ctx, value, state, resolved)
		if err != nil {
			return nil, err
		}

		if message != "" {
			invalid.Add(field.fieldName(), message)
		} else {
			values[field.fieldName()] = field.dehydrate(value)
		}
	}

	if len(invalid) > 0 {
		return invalid, nil
	}

	if f.submit == nil {
		return nil, nil
	}

	return nil, f.submit(newContext(ctx, values))
}

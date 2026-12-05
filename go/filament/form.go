package filament

import (
	"context"
	"encoding/json"
	"fmt"

	"go.laravel.com/validation"
)

// Form is a form in a page's schema. Its panel serves a route that validates
// the fields' values and passes them to the [Form.WithSubmit] handler, and a
// route that loads select options.
type Form struct {
	key         string
	schema      []Component
	submitLabel string
	fill        func(ctx context.Context) (any, error)
	submit      func(ctx context.Context, state FormState) error
}

// NewForm returns a form. key tells the page's forms apart in their URLs.
func NewForm(key string) *Form {
	return &Form{key: key, submitLabel: "Save"}
}

// WithSchema sets the fields and other components inside the form.
func (f *Form) WithSchema(components ...Component) *Form {
	f.schema = components

	return f
}

// WithSubmitLabel sets the label of the submit button.
func (f *Form) WithSubmitLabel(label string) *Form {
	f.submitLabel = label

	return f
}

// WithFill loads the form's initial values each time the page renders, such
// as a record's attributes. fill returns a value that encodes to a JSON
// object; fields without a value there use their defaults.
func (f *Form) WithFill(fill func(ctx context.Context) (any, error)) *Form {
	f.fill = fill

	return f
}

// WithSubmit handles a valid submission. state holds the values of the form's
// enabled fields; [FormState.Decode] copies them into a struct. The page then
// reloads with the form's values.
func (f *Form) WithSubmit(submit func(ctx context.Context, state FormState) error) *Form {
	f.submit = submit

	return f
}

// Node returns the form as the frontend receives it, without loading its
// values.
func (f *Form) Node() Node {
	return Node{Type: "form", Props: f.props("", FormState{}), Schema: nodes(f.schema)}
}

func (f *Form) render(sc scope) (Node, error) {
	action := sc.url + "/forms/" + f.key

	state, err := f.initialState(sc.ctx)
	if err != nil {
		return Node{}, err
	}

	children, err := renderAll(f.schema, scope{ctx: sc.ctx, url: sc.url, state: state})
	if err != nil {
		return Node{}, err
	}

	return Node{Type: "form", Props: f.props(action, state), Schema: children}, nil
}

func (f *Form) props(action string, state FormState) map[string]any {
	return map[string]any{
		"action":      action,
		"optionsUrl":  action + "/options",
		"state":       state,
		"submitLabel": f.submitLabel,
	}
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
	filled := FormState{}

	if f.fill != nil {
		value, err := f.fill(ctx)
		if err != nil {
			return nil, err
		}

		raw, err := json.Marshal(value)
		if err != nil {
			return nil, fmt.Errorf("filament: encoding the values of the form %q: %w", f.key, err)
		}

		if err := json.Unmarshal(raw, &filled); err != nil {
			return nil, fmt.Errorf("filament: the values of the form %q aren't a JSON object: %w", f.key, err)
		}
	}

	state := FormState{}
	for _, field := range f.fields() {
		if value, ok := filled[field.fieldName()]; ok {
			state[field.fieldName()] = value
		} else {
			state[field.fieldName()] = field.defaultValue()
		}
	}

	return state, nil
}

// submittedState returns the values that validation and callbacks see for a
// submission: each enabled field's submitted value or default, and each
// disabled field's initial value, since the user can't change it. Keys that
// aren't fields are dropped.
func (f *Form) submittedState(ctx context.Context, input map[string]any) (FormState, error) {
	fields := f.fields()

	var initial FormState

	for _, field := range fields {
		if field.isDisabled() {
			var err error
			if initial, err = f.initialState(ctx); err != nil {
				return nil, err
			}

			break
		}
	}

	state := FormState{}

	for _, field := range fields {
		name := field.fieldName()

		switch value, ok := input[name]; {
		case field.isDisabled():
			state[name] = initial[name]
		case ok:
			state[name] = value
		default:
			state[name] = field.defaultValue()
		}
	}

	return state, nil
}

// handleSubmit validates submitted values and passes the enabled fields'
// values to the submit handler. It returns the validation errors, if any.
func (f *Form) handleSubmit(ctx context.Context, input map[string]any) (validation.Errors, error) {
	state, err := f.submittedState(ctx, input)
	if err != nil {
		return nil, err
	}

	values := FormState{}

	var invalid validation.Errors

	for _, field := range f.fields() {
		if field.isDisabled() {
			continue
		}

		value := state[field.fieldName()]

		message, err := field.validate(ctx, value, state)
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

	return nil, f.submit(ctx, values)
}

// options returns the options of the select name for the submitted values
// input: the ones matching search for a select that searches the server,
// otherwise its options for those values. ok is false when the form has no
// such select.
func (f *Form) options(ctx context.Context, name string, search *string, input map[string]any) ([]SelectOption, bool, error) {
	for _, field := range f.fields() {
		selectField, isSelect := field.(*Select)
		if !isSelect || selectField.name != name {
			continue
		}

		state, err := f.submittedState(ctx, input)
		if err != nil {
			return nil, true, err
		}

		var options []SelectOption

		if search != nil && selectField.search != nil {
			options, err = selectField.search(ctx, state, *search)
		} else {
			options, err = selectField.resolveOptions(ctx, state)
		}

		if options == nil {
			options = []SelectOption{}
		}

		return options, true, err
	}

	return nil, false, nil
}

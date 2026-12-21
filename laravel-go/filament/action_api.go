package filament

import (
	"cmp"
	"context"
	"errors"
	"maps"
	"reflect"
	"strings"

	"go.laravel.com/validation"
	"go.laravel.com/web"
)

// ActionAPI configures the HTTP representation of a shared record handler.
type ActionAPI struct {
	input       map[string]string
	inputUsing  any
	resultType  reflect.Type
	resultUsing func(*Context, any) (any, error)
}

// API replaces the HTTP settings. The resource must also enable its API.
func (a *Action) API[V bool | *ActionAPI | func(*ActionAPI) *ActionAPI | func(*ActionAPI)](api V) *Action {
	settings := &ActionAPI{}
	switch configure := any(api).(type) {
	case bool:
		if !configure {
			a.api = nil
			return a
		}
	case *ActionAPI:
		settings = configure
	case func(*ActionAPI) *ActionAPI:
		settings = cmp.Or(configure(settings), settings)
	case func(*ActionAPI):
		configure(settings)
	}
	a.api = new(*settings)

	return a
}

// Input maps public input names to action field names.
func (a *ActionAPI) Input(input map[string]string) *ActionAPI {
	if input == nil {
		panic("filament: use WithoutInput to restore inferred input")
	}
	a.input = maps.Clone(input)
	a.inputUsing = nil

	return a
}

// InputUsing replaces field inference with independent validation and mapping.
func (a *ActionAPI) InputUsing[T, Input any](prepare func(context.Context, *T, map[string]any) (Input, error)) *ActionAPI {
	if prepare == nil {
		panic("filament: use WithoutInput to restore inferred input")
	}
	a.input = nil
	a.inputUsing = prepare

	return a
}

// WithoutInput restores field inference without changing the result projection.
func (a *ActionAPI) WithoutInput() *ActionAPI {
	a.input = nil
	a.inputUsing = nil

	return a
}

// ResultUsing projects the native result after the handler's transaction.
func (a *ActionAPI) ResultUsing[Result, Projection any](project func(*Context, Result) (Projection, error)) *ActionAPI {
	if project == nil {
		panic("filament: use WithoutResultUsing to remove the result projection")
	}
	a.resultType = reflect.TypeFor[Result]()
	a.resultUsing = func(ctx *Context, result any) (any, error) {
		value, _ := result.(Result)
		return project(ctx, value)
	}

	return a
}

// WithoutResultUsing keeps the handler's result private without changing input.
func (a *ActionAPI) WithoutResultUsing() *ActionAPI {
	a.resultType = nil
	a.resultUsing = nil

	return a
}

func (r *Resource[T]) apiActions() actionRegistry {
	actions := actionRegistry{}
	for name, action := range r.actionRegistry {
		if action.template.api != nil {
			actions[name] = action
		}
	}

	return actions
}

func (a *Action) checkAPI() error {
	if a.api.inputUsing != nil {
		return nil
	}
	fields := map[string]bool{}
	if a.actionSchema != nil {
		if a.actionSchema.dynamic() {
			return errors.New("use InputUsing for a dynamic action schema")
		}
		schema := a.actionSchema.value
		for _, component := range schema.components {
			field, ok := component.(Field)
			if !ok || field.base().kind == "hidden" || strings.Contains(field.base().name, ".") || fields[field.base().name] {
				return errors.New("use InputUsing unless the action has distinct, editable, flat fields")
			}
			fields[field.base().name] = true
		}
		if _, err := resolveTree(schema, nil, resolveMode{direct: true}); err != nil {
			return err
		}
	}
	if a.api.input == nil {
		a.api.input = make(map[string]string, len(fields))
		for name := range fields {
			a.api.input[name] = name
		}
	} else {
		for name, field := range a.api.input {
			if strings.TrimSpace(name) == "" || !fields[field] {
				return errors.New("each API input needs a distinct action field")
			}
			delete(fields, field)
		}
		if len(fields) != 0 {
			return errors.New("map every action field or use InputUsing")
		}
	}

	return nil
}

func actionInput[T, Input any](ctx context.Context, record *T, action *Action, raw map[string]any) (Input, error) {
	api := action.api
	if api.inputUsing != nil {
		return api.inputUsing.(func(context.Context, *T, map[string]any) (Input, error))(ctx, record, raw)
	}
	var input Input
	mapped := map[string]any{}
	for name, value := range raw {
		field, ok := api.input[name]
		if !ok {
			var invalid validation.Errors
			// An unexpected public name may coincide with a private field name.
			invalid.Add("", "Unexpected action input.")

			return input, &web.InputError{Fields: invalid}
		}
		mapped[field] = value
	}
	if action.actionSchema == nil {
		return input, nil
	}
	form := NewForm("input").
		Subject(NewSubject[T]().ResolveUsing(func(*Context) (*T, error) { return record, nil })).
		Schema(action.actionSchema.value).
		SubmitDirectly(true).
		SubmitUsing(func(_ *Context, values Input) error {
			input = values
			return nil
		})
	err := form.submitOnce(ctx, "input", mapped)

	return input, err
}

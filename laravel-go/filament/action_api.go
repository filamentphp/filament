package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"

	"go.laravel.com/validation"
	"go.laravel.com/web"
)

// ActionAPI configures the HTTP representation of a shared record handler.
type ActionAPI struct {
	input        map[string]string
	inputUsing   any
	inputSchema  map[string]any
	resultType   reflect.Type
	resultUsing  func(*Context, any) (any, error)
	resultSchema map[string]any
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

// InputSchema describes `meta.input` in OpenAPI as this JSON Schema object,
// such as input that InputUsing validates, without validating or mapping it.
func (a *ActionAPI) InputSchema(schema map[string]any) *ActionAPI {
	a.inputSchema = actionSchemaSnapshot(schema, "input", "WithoutInputSchema")

	return a
}

// WithoutInputSchema restores the description inferred from the action's
// fields, or any object for InputUsing.
func (a *ActionAPI) WithoutInputSchema() *ActionAPI {
	a.inputSchema = nil

	return a
}

// ResultSchema describes what ResultUsing returns as `meta.result` in OpenAPI,
// without checking it, on an action that isn't retryable. A retryable action
// and a results route describe the readable values the receipt stores.
func (a *ActionAPI) ResultSchema(schema map[string]any) *ActionAPI {
	a.resultSchema = actionSchemaSnapshot(schema, "result", "WithoutResultSchema")

	return a
}

// WithoutResultSchema describes the result of ResultUsing as any value.
func (a *ActionAPI) WithoutResultSchema() *ActionAPI {
	a.resultSchema = nil

	return a
}

func actionSchemaSnapshot(schema map[string]any, part, restore string) map[string]any {
	if schema == nil {
		panic("filament: use " + restore + " to restore the default " + part + " description")
	}
	snapshot, err := wire.Object(schema)
	if err != nil {
		panic(fmt.Errorf("filament: invalid action %s schema: %w", part, err))
	}

	return snapshot
}

// inputJSONSchema describes `meta.input` as InputSchema sets it, as any object
// for InputUsing, or as the fields under their public names.
func (a *ActionAPI) inputJSONSchema(action *Action) map[string]any {
	if a.inputSchema != nil {
		return cloneValue(a.inputSchema).(map[string]any)
	}
	var inferred map[string]any
	if a.inputUsing == nil {
		inferred = action.inputJSONSchema()
	}
	if inferred == nil {
		return map[string]any{"type": "object"}
	}

	public := make(map[string]string, len(a.input))
	for name, field := range a.input {
		public[field] = name
	}
	properties := map[string]any{}
	for field, schema := range inferred["properties"].(map[string]any) {
		properties[cmp.Or(public[field], field)] = schema
	}
	schema := map[string]any{"type": "object", "properties": properties, "additionalProperties": false}
	if fields := inferred["required"].([]string); len(fields) > 0 {
		required := make([]string, len(fields))
		for index, field := range fields {
			required[index] = cmp.Or(public[field], field)
		}
		schema["required"] = required
	}

	return schema
}

// inputJSONSchema describes the input inferred from the fixed settings of the
// action's fields, keyed by field name, or returns nil unless they're a fixed,
// flat list. Every interface maps it to its own names and validates input
// separately.
func (a *Action) inputJSONSchema() map[string]any {
	if a.actionSchema != nil && a.actionSchema.dynamic() {
		return nil
	}

	properties := map[string]any{}
	required := []string{}
	if a.actionSchema != nil {
		for _, component := range a.actionSchema.value.components {
			field, ok := component.(Field)
			if !ok || field.base().kind == "hidden" || field.ItemSchema() != nil || strings.Contains(field.base().name, ".") {
				return nil
			}
			settings := field.base()
			// The API accepts and ignores values that the field doesn't submit.
			input, described := settings.describeInput()
			if !described {
				continue
			}
			schema := input.schema
			if input.required {
				required = append(required, settings.name)
			}
			if kind, typed := schema["type"]; typed && input.nullable {
				schema["type"] = nullable(kind)
				if enum, ok := schema["enum"].([]any); ok {
					schema["enum"] = append(slices.Clone(enum), nil)
				}
			}
			properties[settings.name] = schema
		}
	}

	return map[string]any{"type": "object", "properties": properties, "required": required}
}

// nullable adds "null" to a JSON Schema type, which may already be a list.
func nullable(kind any) []any {
	var kinds []any
	switch kind := kind.(type) {
	case []any:
		kinds = slices.Clone(kind)
	case []string:
		for _, name := range kind {
			kinds = append(kinds, name)
		}
	default:
		kinds = []any{kind}
	}
	if slices.Contains(kinds, any("null")) {
		return kinds
	}

	return append(kinds, "null")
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
	if a.api.resultSchema != nil && (a.retryable || a.api.resultUsing == nil) {
		return errors.New("use `ResultSchema()` to describe `ResultUsing()` on an action that isn't retryable")
	}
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

func (api *ActionAPI) mapInput(ctx context.Context, raw map[string]any) (map[string]any, error) {
	mapped := map[string]any{}
	for name, value := range raw {
		field, ok := api.input[name]
		if !ok {
			var invalid validation.Errors
			// An unexpected public name may coincide with a private field name.
			invalid.Add("", localization.Get(ctx, "filament-actions::action.validation.unexpected_input"))

			return nil, &web.InputError{Fields: invalid}
		}
		mapped[field] = value
	}

	return mapped, nil
}

func actionInput[T, Input any](ctx context.Context, record *T, action *Action, raw map[string]any) (Input, error) {
	api := action.api
	if api.inputUsing != nil {
		return api.inputUsing.(func(context.Context, *T, map[string]any) (Input, error))(ctx, record, raw)
	}
	var input Input
	mapped, err := api.mapInput(ctx, raw)
	if err != nil {
		return input, err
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
	err = form.submitOnce(ctx, "input", mapped)

	return input, err
}

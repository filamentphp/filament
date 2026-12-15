package filament

import (
	"context"
	"fmt"
	"reflect"
	"strconv"
	"strings"

	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

// resolveValidation works out the field's ValidationAttribute,
// ValidationMessages and Rules into resolved, which only validation reads.
func (f *fieldSettings) resolveValidation(ctx context.Context, state *FormState, resolved *ResolvedField) error {
	var err error
	if resolved.attribute, err = f.attributeName.resolve(ctx, state); err != nil {
		return err
	}

	if resolved.messages, err = f.messages.resolve(ctx, state); err != nil {
		return err
	}

	resolved.rules = nil
	for _, rules := range f.rules {
		resolvedRules, err := rules.resolve(ctx, state)
		if err != nil {
			return err
		}
		resolved.rules = append(resolved.rules, resolvedRules...)
	}

	return nil
}

// checkRules returns the message of the field's first failing Rule, or ""
// when they pass. values holds the form's values as rules see them, and
// container the levels of the state path of the object around the field,
// which the rules check the field within, keyed by its name, so
// [validation.Field.Other] reads its siblings as [Context.Get] does.
func (f *formField) checkRules(ctx *Context, state, values *FormState, container []string, resolved ResolvedField) (message string, err error) {
	rules := resolved.rules
	if len(rules) == 0 {
		return "", nil
	}

	data := values.values()
	if len(container) > 0 {
		around, _ := getPath(values, strings.Join(container, "."))
		data, _ = around.(map[string]any)
	}

	data, _ = ruleValue(data).(map[string]any)
	if data == nil {
		data = map[string]any{}
	}

	target, pointer, err := ruleTarget(f.name)
	if err != nil {
		return "", err
	}

	// The host panics for rules it can't build, such as rule.Same pointing
	// at a Go field the target doesn't have, so the request fails naming
	// the field instead.
	defer func() {
		if recovered := recover(); recovered != nil {
			err = fmt.Errorf("filament: the rules of the field %q can't run: %v", resolved.path, recovered)
		}
	}()

	var validator validation.Validator

	failed, err := validator.Validate(ctx, validation.Input{
		Target: target,
		Data:   data,
		Fields: []validation.FieldRules{rule.Field(pointer, append([]validation.Rule{rule.Bail}, rules...)...).Label(resolved.ValidationLabel())},
	})
	if err != nil {
		return "", err
	}

	for _, field := range failed {
		if len(field.Messages) > 0 {
			return field.Messages[0], nil
		}
	}

	return "", nil
}

// ruleTarget returns a pointer to a struct, built for the field name, whose
// only value, which pointer points at, is at the name within the struct.
// The host takes a `.` in a JSON name as path syntax, so each level of a
// name such as `address.city` is a nested struct.
func ruleTarget(name string) (target any, pointer *any, err error) {
	segments := strings.Split(name, ".")
	valueType := reflect.TypeFor[any]()

	for index := len(segments) - 1; index >= 0; index-- {
		segment := segments[index]
		if segment == "" || segment == "*" || segment == "-" || strings.ContainsAny(segment, `,"`) {
			return nil, nil, fmt.Errorf("filament: the field %q has Rules, which can't check a name with an empty level, `*`, `-`, `,` or `\"`", name)
		}

		valueType = reflect.StructOf([]reflect.StructField{{
			Name: "Value",
			Type: valueType,
			Tag:  reflect.StructTag("json:" + strconv.Quote(segment)),
		}})
	}

	created := reflect.New(valueType)

	leaf := created.Elem()
	for leaf.Kind() == reflect.Struct {
		leaf = leaf.Field(0)
	}

	return created.Interface(), leaf.Addr().Interface().(*any), nil
}

// ruleValue returns value as rules read it: each repeater's [Items] as an
// object of its items' values keyed by item key, as the browser sends them,
// so [validation.Field.Other] reads a path such as `members.k1.email` that
// [Context.Get] reads.
func ruleValue(value any) any {
	switch value := value.(type) {
	case Items:
		keyed := make(map[string]any, len(value))
		for _, item := range value {
			keyed[item.Key] = ruleValue(item.Values)
		}

		return keyed
	case map[string]any:
		if value == nil {
			return nil
		}

		converted := make(map[string]any, len(value))
		for key, inner := range value {
			converted[key] = ruleValue(inner)
		}

		return converted
	case []any:
		if value == nil {
			return nil
		}

		converted := make([]any, len(value))
		for index, inner := range value {
			converted[index] = ruleValue(inner)
		}

		return converted
	}

	return value
}

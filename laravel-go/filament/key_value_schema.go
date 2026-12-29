package filament

import (
	"context"
	"maps"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

func init() {
	fields.KeyValueSchema = func(settings fields.KeyValueSettings) any {
		key := NewTextInput("key")
		key.label = besideItems(settings.KeyLabel.(Prop[string]))
		key.placeholder = besideItems(settings.KeyPlaceholder.(Prop[string]))
		key.readOnly = besideItems(not(settings.EditableKeys.(Prop[bool])))
		key.Rules(func(ctx *Context) ([]validation.Rule, error) {
			if value := ctx.Get("value"); value == nil || value == "" {
				return nil, nil
			}

			return []validation.Rule{rule.Required}, nil
		}).Rules(func(ctx *Context) ([]validation.Rule, error) {
			return []validation.Rule{uniqueKey(ctx, key)}, nil
		})

		value := &keyValueInput{placeholder: besideItems(settings.ValuePlaceholder.(Prop[string])), readOnly: besideItems(not(settings.EditableValues.(Prop[bool])))}
		value.FieldBase = NewFieldBase(value, "key-value-input", "value")
		value.label = besideItems(settings.ValueLabel.(Prop[string]))

		schema := fixed(NewSchema(key, value))

		return &schema
	}
}

// uniqueKey compares exact text, unlike [FieldBase.Distinct], which treats
// "1" and "01" as the same value.
func uniqueKey(ctx *Context, key *TextInput) validation.Rule {
	return rule.Func(func(_ context.Context, field validation.Field) error {
		if blank(field.Value) {
			return nil
		}
		siblings := key.siblingRepeaterItemStates(ctx, ctx.where.validationValues)
		if ctx.where.validatingItem {
			if err := normalizeDistinctSiblings(ctx, siblings); err != nil {
				return err
			}
		}
		if slices.Contains(slices.Collect(maps.Values(siblings)), field.Value) {
			return &validation.Failure{Rule: "distinct"}
		}

		return nil
	})
}

// keyValueInput is the value of a key-value row, which keeps the type of a
// value the user leaves alone.
type keyValueInput struct {
	FieldBase[*keyValueInput]

	placeholder Prop[string]
	readOnly    Prop[bool]
}

func (k *keyValueInput) ShowsConflictValues(*Context) (bool, error) { return true, nil }

func (k *keyValueInput) LocalItemSupport() LocalItemSupport {
	if HasCallbacks(k.placeholder, k.readOnly) {
		return LocalItemSupport{}
	}

	return LocalItemSupport{Component: k, FixedDefault: true}
}

func (k *keyValueInput) BrowserState(_ *Context, value any) (any, error) {
	return wire.BrowserNumber(value), nil
}

func (k *keyValueInput) SubmittedState(_ *Context, value any) (any, error) {
	if value == "" {
		return nil, nil
	}

	return value, nil
}

func (k *keyValueInput) ValidateState(ctx *Context, value any, field ResolvedField) (string, error) {
	switch value.(type) {
	case []any, map[string]any:
		return field.ValidationMessage("scalar", localization.Get(ctx, "filament-forms::validation.key_value.value")), nil
	}

	return "", nil
}

func (k *keyValueInput) Props(*Context, ResolvedField) (any, error) {
	return map[string]any{
		"placeholder": MapProp(k.placeholder, wire.TextOrNull),
		"readOnly":    k.readOnly,
	}, nil
}

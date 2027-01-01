package forms

import (
	"fmt"
	"maps"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// optionList holds the settings [Radio], [CheckboxList] and [ToggleButtons]
// share for a flat list of options: their grid and the conditions that
// disable them.
type optionList[Self any] struct {
	self          Self
	options       filament.Prop[[]SelectOption]
	optionsError  error
	columns       filament.Columns
	gridDirection filament.Prop[filament.GridDirection]
	disabling     optionDisabling
}

// describedOptionList adds the descriptions [Radio] and [CheckboxList] show
// below their options' labels.
type describedOptionList[Self any] struct {
	optionList[Self]

	descriptions filament.Prop[map[string]any]
}

// setOptions replaces the options, checking every result of an expression
// with validate.
func (o *optionList[Self]) setOptions[V filament.SelectOptionSetting](options V, validate func([]SelectOption) error) {
	o.optionsError = nil
	if expression, ok := any(options).(filament.Expression[[]SelectOption]); ok {
		o.optionsError = fields.MapExpressionResults(&expression, func(value any) (any, error) {
			options := value.([]SelectOption)
			if options == nil {
				return []SelectOption{}, nil
			}

			return options, validate(options)
		})
		o.options = filament.NewSelectOptionsProp(expression)
	} else {
		o.options = filament.NewSelectOptionsProp(options)
	}
}

type optionDescriptionSetting interface {
	map[string]string | map[string]filament.HTMLString |
		func(ctx *filament.Context) (map[string]string, error) | func(ctx *filament.Context) (map[string]filament.HTMLString, error) |
		filament.Expression[map[string]string] | filament.Expression[map[string]filament.HTMLString]
}

// Descriptions sets supporting text keyed by option value.
func (o *describedOptionList[Self]) Descriptions[V optionDescriptionSetting](descriptions V) Self {
	switch descriptions := any(descriptions).(type) {
	case map[string]string:
		o.descriptions = filament.NewProp[map[string]any](descriptionMap(descriptions))
	case map[string]filament.HTMLString:
		o.descriptions = filament.NewProp[map[string]any](descriptionMap(descriptions))
	case func(*filament.Context) (map[string]string, error):
		o.descriptions = descriptionCallback(descriptions)
	case func(*filament.Context) (map[string]filament.HTMLString, error):
		o.descriptions = descriptionCallback(descriptions)
	case filament.Expression[map[string]string]:
		o.descriptions = descriptionExpression(filament.Expression[map[string]any](descriptions))
	case filament.Expression[map[string]filament.HTMLString]:
		o.descriptions = descriptionExpression(filament.Expression[map[string]any](descriptions))
	}

	return o.self
}

// Description returns a string, a [filament.HTMLString] or nil when absent.
func (o *describedOptionList[Self]) Description(ctx *filament.Context, value string) (any, error) {
	descriptions, err := o.optionDescriptions(ctx)

	return descriptions[value], err
}

// HasDescription reports whether the option has a description, even an empty one.
func (o *describedOptionList[Self]) HasDescription(ctx *filament.Context, value string) (bool, error) {
	descriptions, err := o.optionDescriptions(ctx)
	_, ok := descriptions[value]

	return ok, err
}

// Columns updates the option count per row at the specified breakpoints.
// An integer sets the count from the lg breakpoint.
func (o *optionList[Self]) Columns[V int | filament.Columns](columns V) Self {
	next := filament.NewColumns(columns)
	if next == nil {
		next = filament.Columns{"lg": 1}
	}
	if o.columns == nil {
		o.columns = next
	} else {
		maps.Copy(o.columns, next)
	}

	return o.self
}

// GridDirection fills the grid by column (the default) or by row.
func (o *optionList[Self]) GridDirection[V filament.GridDirection | func(ctx *filament.Context) (filament.GridDirection, error) | filament.Expression[filament.GridDirection]](direction V) Self {
	o.gridDirection = filament.NewProp[filament.GridDirection](direction)

	return o.self
}

// WithoutGridDirection restores the default column order.
func (o *optionList[Self]) WithoutGridDirection() Self {
	o.gridDirection = filament.Prop[filament.GridDirection]{}

	return o.self
}

type disableOptionSetting interface {
	bool | func(ctx *filament.Context, value, label string) (bool, error)
}

// DisableOptionWhen replaces earlier conditions. Pass true to disable every
// option, false to clear the conditions, or a callback receiving the option's
// string value and plain label, as in [Select.DisableOptionWhen].
func (o *optionList[Self]) DisableOptionWhen[V disableOptionSetting](disable V) Self {
	o.disabling.all, o.disabling.predicates = false, nil

	return o.MergeDisableOptionWhen(disable)
}

// MergeDisableOptionWhen adds a condition to those already set. Each callback
// sees the same state, even if an earlier callback changed its copy.
func (o *optionList[Self]) MergeDisableOptionWhen[V disableOptionSetting](disable V) Self {
	if o.disabling.all {
		return o.self
	}
	switch disable := any(disable).(type) {
	case bool:
		o.disabling.all = disable
	case func(*filament.Context, string, string) (bool, error):
		if disable != nil {
			o.disabling.predicates = append(o.disabling.predicates, disable)
		}
	}

	return o.self
}

// listProps returns the columns and grid direction props.
func (o *optionList[Self]) listProps(ctx *filament.Context) (map[string]any, error) {
	direction, err := filament.OptionalChoiceProp(ctx, o.gridDirection, "", "grid direction", filament.GridDirectionColumn, filament.GridDirectionRow)
	if err != nil {
		return nil, err
	}

	props := map[string]any{"gridDirection": direction}
	if len(o.columns) > 0 {
		props["columns"] = o.columns
	}

	return props, nil
}

// listProps adds the descriptions prop to the columns and grid direction.
func (o *describedOptionList[Self]) listProps(ctx *filament.Context) (map[string]any, error) {
	props, err := o.optionList.listProps(ctx)
	if err != nil {
		return nil, err
	}

	props["descriptions"] = filament.MapProp(o.descriptions, func(descriptions map[string]any) any {
		if descriptions == nil {
			return map[string]any{}
		}

		return descriptions
	})

	return props, nil
}

func (o *describedOptionList[Self]) optionDescriptions(ctx *filament.Context) (map[string]any, error) {
	descriptions, err := o.descriptions.Resolve(ctx)
	if err != nil || len(descriptions) > 0 {
		return descriptions, err
	}
	options, err := o.options.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	descriptions = make(map[string]any)
	for _, option := range options {
		if description := option.Resolve(ctx).Description; description != "" {
			descriptions[option.Value] = description
		}
	}

	return descriptions, nil
}

// browserChoices converts filled numbers and bools in a list of choices to
// text, as option values are, and a single value to a list of it, without
// repeats. Nil and "" hold no choices.
func browserChoices(value any) []any {
	items, isList := value.([]any)
	if !isList {
		if value == nil || value == "" {
			return []any{}
		}
		items = []any{value}
	}

	converted := make([]any, 0, len(items))
	seen := map[string]bool{}
	for _, item := range items {
		item = wire.TextOf(item)
		if text, isText := item.(string); isText {
			if seen[text] {
				continue
			}
			seen[text] = true
		}
		converted = append(converted, item)
	}

	return converted
}

// distinctChoices returns the texts of items, or false when one isn't text,
// one repeats or there are more than limit, the number of enabled options,
// since more values than that can't all be distinct choices.
func distinctChoices(items []any, limit int) (map[string]bool, bool) {
	if len(items) > limit {
		return nil, false
	}
	chosen := make(map[string]bool, len(items))
	for _, item := range items {
		text, isText := item.(string)
		if !isText || chosen[text] {
			return nil, false
		}
		chosen[text] = true
	}

	return chosen, true
}

// allEnabled reports whether each chosen text is an enabled option.
func allEnabled(chosen map[string]bool, enabled map[string]any) bool {
	for text := range chosen {
		if _, found := enabled[text]; !found {
			return false
		}
	}

	return true
}

// validateFlatOptions rejects groups and empty values, naming the field kind.
func validateFlatOptions(kind string, options []SelectOption) error {
	for _, option := range options {
		if isOptionGroup(option) {
			return fmt.Errorf("filament: %s options cannot contain groups", kind)
		}
		if option.Value == "" {
			return fmt.Errorf("filament: %s option values cannot be empty", kind)
		}
	}

	return nil
}

func descriptionMap[T string | filament.HTMLString](descriptions map[string]T) map[string]any {
	result := make(map[string]any, len(descriptions))
	for key, description := range descriptions {
		result[key] = description
	}

	return result
}

func descriptionCallback[T string | filament.HTMLString](callback func(*filament.Context) (map[string]T, error)) filament.Prop[map[string]any] {
	return filament.NewProp[map[string]any](func(ctx *filament.Context) (map[string]any, error) {
		descriptions, err := callback(ctx)

		return descriptionMap(descriptions), err
	})
}

func descriptionExpression(expression filament.Expression[map[string]any]) filament.Prop[map[string]any] {
	if err := fields.MapExpressionResults(&expression, func(value any) (any, error) {
		entries := value.(map[string]any)
		result := make(map[string]any, len(entries))
		for key, text := range entries {
			if markup, ok := text.(map[string]any); ok {
				text = filament.HTMLString(markup["html"].(string))
			}
			result[key] = text
		}

		return result, nil
	}); err != nil {
		panic(err)
	}

	return filament.NewProp[map[string]any](expression)
}

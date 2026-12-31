package forms

import (
	"errors"
	"maps"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Radio lets the user choose one option from a flat list.
type Radio struct {
	filament.FieldBase[*Radio]

	stateName      string
	value          func(*filament.Context) (any, error)
	dynamicDefault bool
	defaultFills   bool
	options        filament.Prop[[]SelectOption]
	optionsError   error
	descriptions   filament.Prop[map[string]any]
	boolean        bool
	trueLabel      *string
	falseLabel     *string
	inline         filament.Prop[bool]
	cards          filament.Prop[bool]
	columns        filament.Columns
	gridDirection  filament.Prop[filament.GridDirection]
	disabling      optionDisabling
}

var _ filament.Field = (*Radio)(nil)

// NewRadio returns a radio group with no option selected.
func NewRadio(name string) *Radio {
	field := &Radio{stateName: name}
	field.FieldBase = filament.NewFieldBase(field, "radio", name)
	fields.DescribeInputUsing(field, field.jsonSchema, nil, func() bool { return field.defaultFills })

	return field
}

// NewRadioFromAttribute returns a radio group named after the case, with its
// attribute's label, rules and options set by [filament.Attribute.Options],
// which mustn't hold groups. Without them, the options come from the field
// type of each request's subject, as [filament.Attribute.GetOptions] infers
// them.
func NewRadioFromAttribute(attributeCase filament.HasAttribute) *Radio {
	field := filament.FromAttribute(attributeCase, NewRadio)
	switch options := fields.AttributeOptions(attributeCase.Attribute()).(type) {
	case []SelectOption:
		field.Options(options)
	case func(*filament.Context) ([]SelectOption, error):
		field.Options(options)
	case filament.Expression[[]SelectOption]:
		field.Options(options)
	}

	return field
}

// NewRadioFromPivotAttribute returns a radio group for a value on the link to
// the parent record, named pivot.{name}, with its attribute's label, rules and
// options, as [filament.FromPivotAttribute] describes. The attribute must set
// its options with [filament.Attribute.Options], without groups.
func NewRadioFromPivotAttribute(attributeCase filament.HasAttribute) *Radio {
	field := filament.FromPivotAttribute(attributeCase, NewRadio)
	switch options := pivotOptions(attributeCase).(type) {
	case []SelectOption:
		field.Options(options)
	case func(*filament.Context) ([]SelectOption, error):
		field.Options(options)
	case filament.Expression[[]SelectOption]:
		field.Options(options)
	}

	return field
}

// Options replaces any earlier options, including [Radio.Boolean]. It accepts
// value and label pairs or the same options as [Select.Options], without
// groups or empty values.
func (r *Radio) Options[V filament.SelectOptionSetting](options V) *Radio {
	r.boolean = false
	r.optionsError = nil
	if expression, ok := any(options).(filament.Expression[[]SelectOption]); ok {
		r.optionsError = fields.MapExpressionResults(&expression, func(value any) (any, error) {
			options := value.([]SelectOption)
			if options == nil {
				return []SelectOption{}, nil
			}

			return options, validateRadioOptions(options)
		})
		r.options = filament.NewSelectOptionsProp(expression)
	} else {
		r.options = filament.NewSelectOptionsProp(options)
	}

	return r
}

type radioDescriptions interface {
	map[string]string | map[string]filament.HTMLString |
		func(ctx *filament.Context) (map[string]string, error) | func(ctx *filament.Context) (map[string]filament.HTMLString, error) |
		filament.Expression[map[string]string] | filament.Expression[map[string]filament.HTMLString]
}

// Descriptions sets supporting text keyed by option value.
func (r *Radio) Descriptions[V radioDescriptions](descriptions V) *Radio {
	switch descriptions := any(descriptions).(type) {
	case map[string]string:
		r.descriptions = filament.NewProp[map[string]any](descriptionMap(descriptions))
	case map[string]filament.HTMLString:
		r.descriptions = filament.NewProp[map[string]any](descriptionMap(descriptions))
	case func(*filament.Context) (map[string]string, error):
		r.descriptions = descriptionCallback(descriptions)
	case func(*filament.Context) (map[string]filament.HTMLString, error):
		r.descriptions = descriptionCallback(descriptions)
	case filament.Expression[map[string]string]:
		r.descriptions = descriptionExpression(filament.Expression[map[string]any](descriptions))
	case filament.Expression[map[string]filament.HTMLString]:
		r.descriptions = descriptionExpression(filament.Expression[map[string]any](descriptions))
	}

	return r
}

// Description returns a string, a [filament.HTMLString] or nil when absent.
func (r *Radio) Description(ctx *filament.Context, value string) (any, error) {
	descriptions, err := r.optionDescriptions(ctx)

	return descriptions[value], err
}

// HasDescription reports whether the option has a description, even an empty one.
func (r *Radio) HasDescription(ctx *filament.Context, value string) (bool, error) {
	descriptions, err := r.optionDescriptions(ctx)
	_, ok := descriptions[value]

	return ok, err
}

// Boolean replaces the options with Yes and No and submits a bool or nil.
func (r *Radio) Boolean() *Radio {
	r.boolean, r.trueLabel, r.falseLabel = true, nil, nil
	r.options = filament.Prop[[]SelectOption]{}
	r.optionsError = nil

	return r
}

// BooleanTrueLabel replaces the Yes label set by [Radio.Boolean].
func (r *Radio) BooleanTrueLabel(label string) *Radio {
	r.trueLabel = new(label)

	return r
}

// BooleanFalseLabel replaces the No label set by [Radio.Boolean].
func (r *Radio) BooleanFalseLabel(label string) *Radio {
	r.falseLabel = new(label)

	return r
}

// Default supplies the choice when the form fills no value.
func (r *Radio) Default[V string | bool | func(ctx *filament.Context) (string, error) | func(ctx *filament.Context) (bool, error) | filament.Expression[string] | filament.Expression[bool]](value V) *Radio {
	switch value := any(value).(type) {
	case bool, func(*filament.Context) (bool, error), filament.Expression[bool]:
		r.value, r.dynamicDefault, r.defaultFills = defaultChoice[bool](value)
	default:
		r.value, r.dynamicDefault, r.defaultFills = defaultChoice[string](value)
	}

	return r
}

// Inline displays the options beside each other instead of in a grid.
func (r *Radio) Inline[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](inline V) *Radio {
	r.inline = filament.NewProp[bool](inline)

	return r
}

// Cards displays each option in a card.
func (r *Radio) Cards[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](cards V) *Radio {
	r.cards = filament.NewProp[bool](cards)

	return r
}

// Columns updates the option count per row at the specified breakpoints.
// An integer sets the count from the lg breakpoint.
func (r *Radio) Columns[V int | filament.Columns](columns V) *Radio {
	next := filament.NewColumns(columns)
	if next == nil {
		next = filament.Columns{"lg": 1}
	}
	if r.columns == nil {
		r.columns = next
	} else {
		maps.Copy(r.columns, next)
	}

	return r
}

// GridDirection fills the grid by column (the default) or by row.
func (r *Radio) GridDirection[V filament.GridDirection | func(ctx *filament.Context) (filament.GridDirection, error) | filament.Expression[filament.GridDirection]](direction V) *Radio {
	r.gridDirection = filament.NewProp[filament.GridDirection](direction)

	return r
}

// WithoutGridDirection restores the default column order.
func (r *Radio) WithoutGridDirection() *Radio {
	r.gridDirection = filament.Prop[filament.GridDirection]{}

	return r
}

type disableOptionSetting interface {
	bool | func(ctx *filament.Context, value, label string) (bool, error)
}

// DisableOptionWhen replaces earlier conditions. Pass true to disable every
// option, false to clear the conditions, or a callback receiving the option's
// string value and plain label, as in [Select.DisableOptionWhen].
func (r *Radio) DisableOptionWhen[V disableOptionSetting](disable V) *Radio {
	r.disabling.all, r.disabling.predicates = false, nil

	return r.MergeDisableOptionWhen(disable)
}

// MergeDisableOptionWhen adds a condition to those already set. Each callback
// sees the same state, even if an earlier callback changed its copy.
func (r *Radio) MergeDisableOptionWhen[V disableOptionSetting](disable V) *Radio {
	if r.disabling.all {
		return r
	}
	switch disable := any(disable).(type) {
	case bool:
		r.disabling.all = disable
	case func(*filament.Context, string, string) (bool, error):
		if disable != nil {
			r.disabling.predicates = append(r.disabling.predicates, disable)
		}
	}

	return r
}

// EnabledOptions returns the current labels keyed by the values the user can choose.
func (r *Radio) EnabledOptions(ctx *filament.Context) (map[string]any, error) {
	options, err := r.loadedOptions(ctx)
	if err != nil {
		return nil, err
	}

	return enabledLabels(options), nil
}

// DisableOptionsWhenSelectedInSiblingRepeaterItems disables other items'
// choices and enables distinct validation and live updates.
func (r *Radio) DisableOptionsWhenSelectedInSiblingRepeaterItems() *Radio {
	r.disabling.siblings = true

	return r.Distinct().Live(true)
}

// FixIndistinctState clears the same choice in other repeater items.
func (r *Radio) FixIndistinctState[V bool | func(ctx *filament.Context) (bool, error)](condition V) *Radio {
	r.disabling.fixIndistinctChoices(&r.FieldBase, r.stateName, filament.NewProp[bool](condition))

	return r.Live(condition)
}

// DependsOnSiblingItems refreshes options disabled by other items' choices.
func (r *Radio) DependsOnSiblingItems() bool { return r.disabling.siblings }

// LocalItemSupport lets the browser render options that need no callbacks.
func (r *Radio) LocalItemSupport() filament.LocalItemSupport {
	if len(r.disabling.predicates) > 0 || filament.HasCallbacks(r.options, r.descriptions, r.inline, r.cards, r.gridDirection) {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{Component: r, FixedDefault: !r.dynamicDefault}
}

// DefaultState leaves the raw default for FillUsing before BrowserState.
func (r *Radio) DefaultState(ctx *filament.Context) (any, error) {
	if r.value == nil {
		return nil, nil
	}

	return r.value(ctx)
}

// BrowserState represents choices as text, using "1" and "0" for [Radio.Boolean].
func (r *Radio) BrowserState(_ *filament.Context, value any) (any, error) {
	if r.boolean {
		value = booleanText(value)
	}
	if text := stateText(wire.TextOf(value)); text != "" {
		return text, nil
	}

	return nil, nil
}

// SubmittedState preserves an empty choice as nil, even for a boolean field.
func (r *Radio) SubmittedState(_ *filament.Context, value any) (any, error) {
	if value == "" {
		return nil, nil
	}

	return value, nil
}

// SubmitValue restores the option's key after validation so Distinct compares
// the browser text instead of treating boolean choices as checkboxes.
func (r *Radio) SubmitValue(ctx *filament.Context, value any) (any, error) {
	if _, ok := value.(string); !ok {
		return value, nil
	}

	var options []SelectOption
	if !r.boolean {
		var err error
		options, err = r.loadedOptions(ctx)
		if err != nil {
			return nil, err
		}
	}

	return submittedChoice(value, options, r.boolean), nil
}

// Validate rejects groups and empty values in fixed options and every expression branch.
func (r *Radio) Validate() error {
	if r.optionsError != nil {
		return r.optionsError
	}
	if options, fixed := r.options.Value(); fixed {
		if err := validateRadioOptions(options); err != nil {
			return err
		}
	}

	return r.FieldBase.Validate()
}

// ValidateState checks the selected value against the current enabled options.
func (r *Radio) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	if value == nil || value == "" {
		return field.RequiredError(nil), nil
	}
	if text, ok := value.(string); ok {
		enabled, err := r.EnabledOptions(ctx)
		if err != nil {
			return "", err
		}
		if _, found := enabled[text]; found {
			return "", nil
		}
	}

	return field.ValidationMessage("in", localization.Get(ctx, "The selected :attribute is invalid.")), nil
}

// Props sends a flat list and preserves option expressions only when the
// server doesn't need to apply a predicate or compare other repeater items.
func (r *Radio) Props(ctx *filament.Context, _ filament.ResolvedField) (any, error) {
	options, err := r.loadedOptions(ctx)
	if err != nil {
		return nil, err
	}
	direction, err := filament.OptionalChoiceProp(ctx, r.gridDirection, "", "grid direction", filament.GridDirectionColumn, filament.GridDirectionRow)
	if err != nil {
		return nil, err
	}

	props := map[string]any{
		"options": options,
		"descriptions": filament.MapProp(r.descriptions, func(descriptions map[string]any) any {
			if descriptions == nil {
				return map[string]any{}
			}

			return descriptions
		}),
		"inline":        r.inline,
		"cards":         r.cards,
		"gridDirection": direction,
	}
	if !r.disabling.configured() {
		props["options"] = filament.ResolvedProp(options, r.options)
	}
	if len(r.columns) > 0 {
		props["columns"] = r.columns
	}

	return props, nil
}

func (r *Radio) jsonSchema(bool) map[string]any {
	schema := map[string]any{"type": "string"}
	if values := fixedOptionValues(r.options, r.boolean); values != nil {
		schema["enum"] = values
	}

	return schema
}

func (r *Radio) optionDescriptions(ctx *filament.Context) (map[string]any, error) {
	descriptions, err := r.descriptions.Resolve(ctx)
	if err != nil || len(descriptions) > 0 {
		return descriptions, err
	}
	options, err := r.options.Resolve(ctx)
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

func (r *Radio) loadedOptions(ctx *filament.Context) ([]SelectOption, error) {
	if r.optionsError != nil {
		return nil, r.optionsError
	}
	options, err := r.options.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if r.boolean {
		trueLabel, falseLabel := localization.Get(ctx, "filament-forms::components.radio.boolean.true"), localization.Get(ctx, "filament-forms::components.radio.boolean.false")
		if r.trueLabel != nil {
			trueLabel = *r.trueLabel
		}
		if r.falseLabel != nil {
			falseLabel = *r.falseLabel
		}
		options = []SelectOption{NewSelectOption("1", trueLabel), NewSelectOption("0", falseLabel)}
	}
	if err := validateRadioOptions(options); err != nil {
		return nil, err
	}

	return r.disabling.apply(ctx, options, r.disabling.siblingChoices(ctx, r, r.stateName))
}

func validateRadioOptions(options []SelectOption) error {
	for _, option := range options {
		if isOptionGroup(option) {
			return errors.New("filament: radio options cannot contain groups")
		}
		if option.Value == "" {
			return errors.New("filament: radio option values cannot be empty")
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

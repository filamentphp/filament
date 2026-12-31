package forms

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Radio lets the user choose one option from a flat list.
type Radio struct {
	filament.FieldBase[*Radio]
	optionList[*Radio]

	stateName      string
	value          func(*filament.Context) (any, error)
	dynamicDefault bool
	defaultFills   bool
	boolean        bool
	trueLabel      *string
	falseLabel     *string
	inline         filament.Prop[bool]
	cards          filament.Prop[bool]
}

var _ filament.Field = (*Radio)(nil)

// NewRadio returns a radio group with no option selected.
func NewRadio(name string) *Radio {
	field := &Radio{stateName: name}
	field.FieldBase = filament.NewFieldBase(field, "radio", name)
	field.optionList.self = field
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
	r.setOptions(options, validateRadioOptions)

	return r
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
	props, err := r.listProps(ctx)
	if err != nil {
		return nil, err
	}

	props["options"], props["inline"], props["cards"] = options, r.inline, r.cards
	if !r.disabling.configured() {
		props["options"] = filament.ResolvedProp(options, r.options)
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
	return validateFlatOptions("radio", options)
}

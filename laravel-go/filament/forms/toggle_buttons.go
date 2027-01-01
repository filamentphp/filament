package forms

import (
	"cmp"
	"fmt"
	"slices"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

var toggleButtonSizes = []filament.Size{filament.SizeExtraSmall, filament.SizeSmall, filament.SizeMedium, filament.SizeLarge, filament.SizeExtraLarge}

// ToggleButtons lets the user choose one option from a group of buttons, or
// several with [ToggleButtons.Multiple]. Its value is one option's value or
// nil, or a list of option values.
type ToggleButtons struct {
	filament.FieldBase[*ToggleButtons]
	optionList[*ToggleButtons]

	stateName      string
	value          func(*filament.Context) (any, error)
	dynamicDefault bool
	defaultFills   bool
	boolean        bool
	trueLabel      *string
	falseLabel     *string
	multiple       filament.Prop[bool]
	inline         filament.Prop[bool]
	grouped        filament.Prop[bool]
	fullWidth      filament.Prop[bool]
	hiddenLabels   filament.Prop[bool]
	size           filament.Prop[filament.Size]
	sizeError      error
	colors         filament.Prop[map[string]filament.Color]
	icons          filament.Prop[map[string]string]
	tooltips       filament.Prop[map[string]string]
}

var _ filament.Field = (*ToggleButtons)(nil)

// NewToggleButtons returns toggle buttons with no option selected.
func NewToggleButtons(name string) *ToggleButtons {
	field := &ToggleButtons{stateName: name}
	field.FieldBase = filament.NewFieldBase(field, "toggle-buttons", name)
	field.self = field
	fields.DescribeInputUsing(field, field.jsonSchema, nil, func() bool { return field.defaultFills })
	fields.InspectSettingsUsing(field, func() map[string]any { return map[string]any{"multiple": field.multiple} })

	return field
}

// NewToggleButtonsFromAttribute returns toggle buttons named after the case,
// with its attribute's label, rules and options set by
// [filament.Attribute.Options], which mustn't hold groups. Without them, the
// options come from the field type of each request's subject, as
// [filament.Attribute.GetOptions] infers them.
func NewToggleButtonsFromAttribute(attributeCase filament.HasAttribute) *ToggleButtons {
	field := filament.FromAttribute(attributeCase, NewToggleButtons)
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

// NewToggleButtonsFromPivotAttribute returns toggle buttons for a value on
// the link to the parent record, named pivot.{name}, with its attribute's
// label, rules and options, as [filament.FromPivotAttribute] describes. The
// attribute must set its options with [filament.Attribute.Options], without
// groups.
func NewToggleButtonsFromPivotAttribute(attributeCase filament.HasAttribute) *ToggleButtons {
	field := filament.FromPivotAttribute(attributeCase, NewToggleButtons)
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

// Options replaces any earlier options, including [ToggleButtons.Boolean]. It
// accepts value and label pairs or the same options as [Select.Options],
// without groups or empty values. Options with an enum's constants take its
// label, color and icon, but not its description.
func (t *ToggleButtons) Options[V filament.SelectOptionSetting](options V) *ToggleButtons {
	t.boolean = false
	t.setOptions(options, validateToggleButtonsOptions)

	return t
}

// Boolean replaces the options with Yes and No, which submit true and false,
// in green and red with check and cross icons that [ToggleButtons.Colors] and
// [ToggleButtons.Icons] replace.
func (t *ToggleButtons) Boolean() *ToggleButtons {
	t.boolean, t.trueLabel, t.falseLabel = true, nil, nil
	t.options = filament.Prop[[]SelectOption]{}
	t.optionsError = nil
	t.colors = filament.NewProp[map[string]filament.Color](map[string]filament.Color{"1": filament.ColorSuccess, "0": filament.ColorDanger})
	t.icons = filament.NewProp[map[string]string](map[string]string{"1": "forms::components.toggle-buttons.boolean.true", "0": "forms::components.toggle-buttons.boolean.false"})

	return t
}

// BooleanTrueLabel replaces the Yes label set by [ToggleButtons.Boolean].
func (t *ToggleButtons) BooleanTrueLabel(label string) *ToggleButtons {
	t.trueLabel = new(label)

	return t
}

// BooleanFalseLabel replaces the No label set by [ToggleButtons.Boolean].
func (t *ToggleButtons) BooleanFalseLabel(label string) *ToggleButtons {
	t.falseLabel = new(label)

	return t
}

// Multiple lets the user select several options, which makes the value a
// list of the selected options' values.
func (t *ToggleButtons) Multiple[V bool | func(ctx *filament.Context) (bool, error)](multiple V) *ToggleButtons {
	t.multiple = filament.NewProp[bool](multiple)

	return t
}

// Default supplies the choice, or the list of choices for
// [ToggleButtons.Multiple], when the form fills no value.
func (t *ToggleButtons) Default[V string | []string | bool | func(ctx *filament.Context) (string, error) | func(ctx *filament.Context) ([]string, error) | func(ctx *filament.Context) (bool, error) | filament.Expression[string] | filament.Expression[[]string] | filament.Expression[bool]](value V) *ToggleButtons {
	switch value := any(value).(type) {
	case []string:
		t.value, t.dynamicDefault, t.defaultFills = defaultChoice[[]string](slices.Clone(value))
	case func(*filament.Context) ([]string, error), filament.Expression[[]string]:
		t.value, t.dynamicDefault, t.defaultFills = defaultChoice[[]string](value)
	case bool, func(*filament.Context) (bool, error), filament.Expression[bool]:
		t.value, t.dynamicDefault, t.defaultFills = defaultChoice[bool](value)
	default:
		t.value, t.dynamicDefault, t.defaultFills = defaultChoice[string](value)
	}

	return t
}

// Inline displays the buttons beside each other instead of in a grid.
func (t *ToggleButtons) Inline[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](inline V) *ToggleButtons {
	t.inline = filament.NewProp[bool](inline)

	return t
}

// Grouped joins the buttons into one compact row.
func (t *ToggleButtons) Grouped[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](grouped V) *ToggleButtons {
	t.grouped = filament.NewProp[bool](grouped)

	return t
}

// FullWidth stretches the buttons across the field.
func (t *ToggleButtons) FullWidth[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](fullWidth V) *ToggleButtons {
	t.fullWidth = filament.NewProp[bool](fullWidth)

	return t
}

// HiddenButtonLabels shows only the buttons' icons. Each label stays the
// button's accessible name.
func (t *ToggleButtons) HiddenButtonLabels[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](hidden V) *ToggleButtons {
	t.hiddenLabels = filament.NewProp[bool](hidden)

	return t
}

// Size sets the size of every button, [filament.SizeMedium] until it's set.
func (t *ToggleButtons) Size[V filament.Size | func(ctx *filament.Context) (filament.Size, error) | filament.Expression[filament.Size]](size V) *ToggleButtons {
	t.size, t.sizeError = filament.NewProp[filament.Size](size), nil
	if expression, ok := any(size).(filament.Expression[filament.Size]); ok {
		t.sizeError = fields.MapExpressionResults(&expression, func(value any) (any, error) {
			if text, isText := value.(string); value == nil || isText && validToggleButtonsSize(filament.Size(text)) {
				return value, nil
			}

			return nil, fmt.Errorf("filament: unsupported toggle buttons size [%v]", value)
		})
		t.size = filament.NewProp[filament.Size](expression)
	}

	return t
}

// Colors sets each button's color, keyed by option value. A nonempty map
// replaces the colors of enum options. A selected button without a color uses
// primary.
func (t *ToggleButtons) Colors[V map[string]filament.Color | func(ctx *filament.Context) (map[string]filament.Color, error)](colors V) *ToggleButtons {
	t.colors = filament.NewProp[map[string]filament.Color](colors)

	return t
}

// Icons sets each button's icon, keyed by option value. A nonempty map
// replaces the icons of enum options.
func (t *ToggleButtons) Icons[V map[string]string | func(ctx *filament.Context) (map[string]string, error)](icons V) *ToggleButtons {
	t.icons = filament.NewProp[map[string]string](icons)

	return t
}

// Tooltips sets each button's plain text tooltip, keyed by option value. An
// empty tooltip shows none.
func (t *ToggleButtons) Tooltips[V map[string]string | func(ctx *filament.Context) (map[string]string, error)](tooltips V) *ToggleButtons {
	t.tooltips = filament.NewProp[map[string]string](tooltips)

	return t
}

// EnabledOptions returns the current labels keyed by the values the user can choose.
func (t *ToggleButtons) EnabledOptions(ctx *filament.Context) (map[string]any, error) {
	options, err := t.loadedOptions(ctx)
	if err != nil {
		return nil, err
	}

	return enabledLabels(options), nil
}

// DisableOptionsWhenSelectedInSiblingRepeaterItems disables other items'
// choices and enables distinct validation and live updates.
func (t *ToggleButtons) DisableOptionsWhenSelectedInSiblingRepeaterItems() *ToggleButtons {
	t.disabling.siblings = true

	return t.Distinct().Live(true)
}

// FixIndistinctState clears the same choices in other repeater items.
func (t *ToggleButtons) FixIndistinctState[V bool | func(ctx *filament.Context) (bool, error)](condition V) *ToggleButtons {
	t.disabling.fixIndistinctChoices(&t.FieldBase, t.stateName, filament.NewProp[bool](condition))

	return t.Live(condition)
}

// DependsOnSiblingItems refreshes options disabled by other items' choices.
func (t *ToggleButtons) DependsOnSiblingItems() bool { return t.disabling.siblings }

// LocalItemSupport lets the browser render options that need no callbacks.
func (t *ToggleButtons) LocalItemSupport() filament.LocalItemSupport {
	if len(t.disabling.predicates) > 0 || filament.HasCallbacks(t.options, t.multiple, t.inline, t.grouped, t.fullWidth, t.hiddenLabels,
		t.size, t.colors, t.icons, t.tooltips, t.gridDirection) {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{Component: t, FixedDefault: !t.dynamicDefault}
}

// DefaultState leaves the raw default for FillUsing before BrowserState.
func (t *ToggleButtons) DefaultState(ctx *filament.Context) (any, error) {
	if t.value == nil {
		return nil, nil
	}

	return t.value(ctx)
}

// BrowserState represents choices as text, using "1" and "0" for
// [ToggleButtons.Boolean]. A multiple choice becomes a list without repeats,
// empty for nil, and a single choice keeps a list's first value.
func (t *ToggleButtons) BrowserState(ctx *filament.Context, value any) (any, error) {
	multiple, err := t.multiple.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if t.boolean {
		value = booleanText(value)
	}
	if !multiple {
		// A list from a dynamic Multiple keeps its first choice, as in a select.
		if items, isList := value.([]any); isList {
			value = nil
			if len(items) > 0 {
				value = items[0]
			}
		}
		if text := stateText(wire.TextOf(value)); text != "" {
			return text, nil
		}

		return nil, nil
	}

	return browserChoices(value), nil
}

// SubmittedState submits nil for a single choice of "" and an empty list for
// a multiple choice the browser holds as nil. A multiple choice keeps "",
// which isn't a list.
func (t *ToggleButtons) SubmittedState(ctx *filament.Context, value any) (any, error) {
	if value != nil && value != "" {
		return value, nil
	}

	multiple, err := t.multiple.Resolve(ctx)
	switch {
	case err != nil:
		return nil, err
	case multiple && value == nil:
		return []any{}, nil
	case !multiple:
		return nil, nil
	}

	return value, nil
}

// SubmitValue submits each chosen option's [SelectOption.Key], or a bool for
// [ToggleButtons.Boolean]. It converts after validation, so rules compare the
// text the browser holds.
func (t *ToggleButtons) SubmitValue(ctx *filament.Context, value any) (any, error) {
	items, isList := value.([]any)
	if _, isText := value.(string); isList && len(items) == 0 || !isList && !isText {
		return value, nil
	}

	var options []SelectOption
	if !t.boolean {
		var err error
		options, err = t.loadedOptions(ctx)
		if err != nil {
			return nil, err
		}
	}

	return submittedChoice(value, options, t.boolean), nil
}

// Validate rejects groups and empty values in fixed options and every
// expression branch, and unsupported fixed sizes.
func (t *ToggleButtons) Validate() error {
	if t.optionsError != nil {
		return t.optionsError
	}
	if options, fixed := t.options.Value(); fixed {
		if err := validateToggleButtonsOptions(options); err != nil {
			return err
		}
	}
	if t.sizeError != nil {
		return t.sizeError
	}
	if size, fixed := t.size.Value(); fixed && !validToggleButtonsSize(size) {
		return fmt.Errorf("filament: unsupported toggle buttons size [%q]", size)
	}

	return t.FieldBase.Validate()
}

// ValidateState checks that a single choice is one enabled option, and a
// multiple choice a list of distinct enabled options. Colors, icons and
// tooltips don't change which values are valid.
func (t *ToggleButtons) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	multiple, err := t.multiple.Resolve(ctx)
	if err != nil {
		return "", err
	}

	invalid := field.ValidationMessage("in", localization.Get(ctx, "The selected :attribute is invalid."))
	items, isList := value.([]any)
	if value == nil || value == "" && !multiple || isList && multiple && len(items) == 0 {
		return field.RequiredError(nil), nil
	}
	if !multiple {
		items = []any{value}
	} else if !isList {
		return invalid, nil
	}

	enabled, err := t.EnabledOptions(ctx)
	if err != nil {
		return "", err
	}
	if chosen, distinct := distinctChoices(items, len(enabled)); !distinct || !allEnabled(chosen, enabled) {
		return invalid, nil
	}

	return "", nil
}

// Props sends a flat list without descriptions, and preserves option
// expressions only when the server doesn't need to apply a predicate or
// compare other repeater items. Colors and icons come from the options'
// enums unless the field sets its own.
func (t *ToggleButtons) Props(ctx *filament.Context, _ filament.ResolvedField) (any, error) {
	options, err := t.loadedOptions(ctx)
	if err != nil {
		return nil, err
	}
	props, err := t.listProps(ctx)
	if err != nil {
		return nil, err
	}

	colors, err := optionSettings(ctx, t.colors, options, func(key any) filament.Color {
		if source, ok := key.(filament.HasColor); ok {
			return source.Color()
		}

		return ""
	})
	if err != nil {
		return nil, err
	}
	for _, color := range colors {
		if _, err := filament.ColorProp(ctx, filament.NewProp[filament.Color](color), "toggle buttons"); err != nil {
			return nil, err
		}
	}
	icons, err := optionSettings(ctx, t.icons, options, func(key any) string {
		if source, ok := key.(filament.HasIcon); ok {
			return source.Icon()
		}

		return ""
	})
	if err != nil {
		return nil, err
	}
	tooltips, err := optionSettings(ctx, t.tooltips, options, func(any) string { return "" })
	if err != nil {
		return nil, err
	}
	size, err := t.size.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if !validToggleButtonsSize(size) {
		return nil, fmt.Errorf("filament: unsupported toggle buttons size [%q]", size)
	}

	props["options"] = options
	if !t.disabling.configured() {
		props["options"] = filament.ResolvedProp(options, t.options)
	}
	props["colors"], props["icons"], props["tooltips"] = colors, icons, tooltips
	props["multiple"], props["inline"], props["grouped"] = t.multiple, t.inline, t.grouped
	props["fullWidth"], props["hiddenButtonLabels"] = t.fullWidth, t.hiddenLabels
	props["size"] = filament.ResolvedProp(cmp.Or(size, filament.SizeMedium), t.size)

	return props, nil
}

// jsonSchema lists fixed options. A required multiple choice needs at least
// one, and a callback that decides Multiple accepts either shape.
func (t *ToggleButtons) jsonSchema(required bool) map[string]any {
	value := map[string]any{"type": "string"}
	if values := fixedOptionValues(t.options, t.boolean); values != nil {
		value["enum"] = values
	}

	multiple, fixed := t.multiple.Value()
	if fixed && !multiple {
		return value
	}

	schema := map[string]any{"type": "array", "items": value, "uniqueItems": true}
	if required {
		schema["minItems"] = 1
	}
	if !fixed {
		return map[string]any{"anyOf": []any{value, schema}}
	}

	return schema
}

func (t *ToggleButtons) loadedOptions(ctx *filament.Context) ([]SelectOption, error) {
	if t.optionsError != nil {
		return nil, t.optionsError
	}
	options, err := t.options.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if t.boolean {
		trueLabel, falseLabel := localization.Get(ctx, "filament-forms::components.toggle_buttons.boolean.true"), localization.Get(ctx, "filament-forms::components.toggle_buttons.boolean.false")
		if t.trueLabel != nil {
			trueLabel = *t.trueLabel
		}
		if t.falseLabel != nil {
			falseLabel = *t.falseLabel
		}
		options = []SelectOption{NewSelectOption("1", trueLabel), NewSelectOption("0", falseLabel)}
	}
	if err := validateToggleButtonsOptions(options); err != nil {
		return nil, err
	}

	options, err = t.disabling.apply(ctx, options, t.disabling.siblingChoices(ctx, t, t.stateName))
	// Buttons have no room for descriptions, including an enum's.
	for index := range options {
		options[index].Description = ""
	}

	return options, err
}

// optionSettings resolves a setting keyed by option value. A nonempty
// setting replaces the options' own, keeping every configured value, since
// options from an expression can change in the browser. Otherwise each
// option's setting comes from its key with fromKey.
func optionSettings[T ~string](ctx *filament.Context, setting filament.Prop[map[string]T], options []SelectOption, fromKey func(key any) T) (map[string]T, error) {
	configured, err := setting.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	result := make(map[string]T, len(configured))
	for value, item := range configured {
		if item != "" {
			result[value] = item
		}
	}
	if len(configured) > 0 {
		return result, nil
	}
	for _, option := range options {
		if item := fromKey(option.Key()); item != "" {
			result[option.Value] = item
		}
	}

	return result, nil
}

func validToggleButtonsSize(size filament.Size) bool {
	return size == "" || slices.Contains(toggleButtonSizes, size)
}

func validateToggleButtonsOptions(options []SelectOption) error {
	return validateFlatOptions("toggle buttons", options)
}

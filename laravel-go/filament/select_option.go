package filament

import (
	"encoding/json"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
)

func init() {
	fields.SetOptionKey = func(option any, value string, key any) {
		choice := option.(*SelectOption)
		choice.Value, choice.key = value, key
	}
}

// SelectOption is a choice shared by attributes and form fields.
type SelectOption struct {
	Value    string
	Label    string
	Disabled bool
	Options  []SelectOption
	key      any
	rich     *optionLabel
}

type optionLabel struct {
	HTML  string `json:"html"`
	Plain string `json:"plain"`
}

// SelectOptionKey is a string, boolean or integer, including named types.
type SelectOptionKey interface {
	~string | ~bool | ~int | ~int8 | ~int16 | ~int32 | ~int64 | ~uint | ~uint8 | ~uint16 | ~uint32 | ~uint64
}

// NewSelectOption keeps the original key alongside the browser's string value.
func NewSelectOption[K SelectOptionKey, V string | HTMLString](value K, label V) SelectOption {
	option := SelectOption{Label: string(label)}
	if text, ok := any(value).(string); ok {
		option.Value = text
	} else {
		option.Value = keys.String(reflect.ValueOf(value))
		option.key = value
	}
	if markup, ok := any(label).(HTMLString); ok {
		option.Label = markup.Plain()
		option.rich = &optionLabel{HTML: string(markup), Plain: option.Label}
	}

	return option
}

// Key returns the original typed key unless Value has been replaced.
func (o SelectOption) Key() any {
	if o.key != nil && keys.String(reflect.ValueOf(o.key)) == o.Value {
		return o.key
	}

	return o.Value
}

// MarshalJSON sends an option as `{"value", "label"}`, with `"disabled":
// true` when it is, and a group as `{"label", "options"}`.
func (o SelectOption) MarshalJSON() ([]byte, error) {
	if o.Options != nil {
		return json.Marshal(selectOptionGroupJSON{Label: o.Label, Options: o.Options})
	}

	return json.Marshal(selectOptionJSON{Value: o.Value, Label: o.WireLabel(), Disabled: o.Disabled})
}

// UnmarshalJSON restores labels when an options expression returns a group
// or a list of options. Never take the plain text from the encoded label.
func (o *SelectOption) UnmarshalJSON(data []byte) error {
	var option struct {
		Value    string          `json:"value"`
		Label    json.RawMessage `json:"label"`
		Disabled bool            `json:"disabled"`
		Options  []SelectOption  `json:"options"`
	}
	if err := json.Unmarshal(data, &option); err != nil {
		return err
	}
	if len(option.Label) > 0 && option.Label[0] == '{' {
		var label optionLabel
		if err := json.Unmarshal(option.Label, &label); err != nil {
			return err
		}
		*o = NewSelectOption(option.Value, HTMLString(label.HTML))
	} else {
		*o = SelectOption{Value: option.Value}
		if err := json.Unmarshal(option.Label, &o.Label); err != nil {
			return err
		}
	}
	o.Disabled, o.Options = option.Disabled, option.Options

	return nil
}

// WireLabel includes the original markup unless Label has been replaced.
func (o SelectOption) WireLabel() any {
	if o.rich != nil && o.Label == o.rich.Plain {
		return *o.rich
	}

	return o.Label
}

type selectOptionJSON struct {
	Value    string `json:"value"`
	Label    any    `json:"label"`
	Disabled bool   `json:"disabled,omitzero"`
}

type selectOptionGroupJSON struct {
	Label   string         `json:"label"`
	Options []SelectOption `json:"options"`
}

// SelectOptionSetting accepts fixed choices, a callback or an expression.
type SelectOptionSetting interface {
	[]SelectOption | [][2]string | func(ctx *Context) ([]SelectOption, error) | Expression[[]SelectOption]
}

// NewSelectOptionsProp copies fixed choices and defers callbacks and expressions.
func NewSelectOptionsProp[V SelectOptionSetting](options V) Prop[[]SelectOption] {
	switch options := any(options).(type) {
	case []SelectOption:
		return fixed(cloneSelectOptions(options))
	case [][2]string:
		choices := make([]SelectOption, len(options))
		for index, pair := range options {
			choices[index] = NewSelectOption(pair[0], pair[1])
		}

		return fixed(choices)
	default:
		return NewProp[[]SelectOption](options)
	}
}

func cloneSelectOptions(options []SelectOption) []SelectOption {
	cloned := slices.Clone(options)
	for index := range cloned {
		cloned[index].Options = slices.Clone(cloned[index].Options)
	}

	return cloned
}

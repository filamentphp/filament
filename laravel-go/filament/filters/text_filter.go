package filters

import (
	"context"
	"reflect"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
)

// TextFilter compares a readable attribute to a scalar value.
type TextFilter struct {
	name          string
	attribute     string
	attributeCase filament.HasAttribute
	label         func(context.Context) (string, error)
	defaultState  func(context.Context) (string, error)
}

type filterDefault interface {
	~string | ~int | ~int8 | ~int16 | ~int32 | ~int64 | ~uint | ~uint8 | ~uint16 | ~uint32 | ~uint64 |
		func(context.Context) (string, error) | func(context.Context) (int, error) | func(context.Context) (int64, error)
}

var _ filament.ListFilter = (*TextFilter)(nil)

// NewTextFilter filters the attribute with the same name by default.
func NewTextFilter(name string) *TextFilter {
	return &TextFilter{name: name, attribute: name}
}

// NewTextFilterFromAttribute filters the case's attribute, keeps the case and
// takes its fixed label.
func NewTextFilterFromAttribute(attributeCase filament.HasAttribute) *TextFilter {
	filter := NewTextFilter(attributeCase.Attribute().Name())
	filter.fromAttribute(attributeCase)

	return filter
}

// AttributeCase returns the case the filter was built from, or nil for a
// filter made with a name.
func (f *TextFilter) AttributeCase() filament.HasAttribute { return f.attributeCase }

// Name returns the key callers pass in [filament.ListOptions.Filters].
func (f *TextFilter) Name() string { return f.name }

// Label replaces the label of the filter's field.
func (f *TextFilter) Label[V string | func(context.Context) (string, error)](label V) *TextFilter {
	f.label = textSetting(label)

	return f
}

// Attribute changes which column this filter compares.
func (f *TextFilter) Attribute(column string) *TextFilter {
	f.attribute = column

	return f
}

// WithoutAttribute restores the attribute with the filter's name.
func (f *TextFilter) WithoutAttribute() *TextFilter {
	return f.Attribute(f.name)
}

// Column returns the attribute to compare.
func (f *TextFilter) Column() string { return f.attribute }

// Default sets the value applied when a table first loads or is reset.
func (f *TextFilter) Default[V filterDefault](state V) *TextFilter {
	switch value := any(state).(type) {
	case func(context.Context) (string, error):
		f.defaultState = defaultCallback(value)
	case func(context.Context) (int, error):
		f.defaultState = defaultCallback(value)
	case func(context.Context) (int64, error):
		f.defaultState = defaultCallback(value)
	default:
		key := keys.String(reflect.ValueOf(value))
		f.defaultState = func(context.Context) (string, error) { return key, nil }
	}

	return f
}

// WithoutDefault removes the table's initial value for this filter.
func (f *TextFilter) WithoutDefault() *TextFilter {
	f.defaultState = nil

	return f
}

// DefaultState returns the input to validate, or an empty string for no default.
func (f *TextFilter) DefaultState(ctx context.Context) (string, error) {
	if f.defaultState == nil {
		return "", nil
	}

	return f.defaultState(ctx)
}

// ResolveValue accepts strings, numbers and booleans.
func (f *TextFilter) ResolveValue(_ context.Context, value any) (any, error) {
	kind := reflect.ValueOf(value).Kind()
	if keys.IsScalar(kind) || kind == reflect.Bool || kind == reflect.Float32 || kind == reflect.Float64 {
		return value, nil
	}

	return nil, filament.InvalidSelection("filters." + f.name)
}

// ForTable returns the context for ResolveValue and the filter's local input.
func (f *TextFilter) ForTable(ctx context.Context) (context.Context, filament.Field, error) {
	label, err := f.fieldLabel(ctx)
	if err != nil {
		return ctx, nil, err
	}
	input := forms.NewTextInput(f.name)
	if label != "" {
		input.Label(label)
	}

	return ctx, input, nil
}

// Clone returns a copy for a list to customize.
func (f *TextFilter) Clone() filament.ListFilter { return new(*f) }

// A label callback or expression takes form context, which filtering a list doesn't have.
func (f *TextFilter) fromAttribute(attributeCase filament.HasAttribute) {
	f.attributeCase = attributeCase
	if label, ok := fields.AttributeLabel(attributeCase.Attribute()); ok {
		f.Label(label)
	}
}

// fieldLabel returns the label set by Label, or an empty string for the
// field's default label.
func (f *TextFilter) fieldLabel(ctx context.Context) (string, error) {
	if f.label == nil {
		return "", nil
	}

	return f.label(ctx)
}

func textSetting[V string | func(context.Context) (string, error)](setting V) func(context.Context) (string, error) {
	switch value := any(setting).(type) {
	case func(context.Context) (string, error):
		if value == nil {
			panic("filament: a filter text setting takes a callback, not nil")
		}

		return value
	case string:
		return func(context.Context) (string, error) { return value, nil }
	}

	return nil
}

func defaultCallback[V string | int | int64](resolve func(context.Context) (V, error)) func(context.Context) (string, error) {
	if resolve == nil {
		panic("filament: Default takes a callback, not nil")
	}

	return func(ctx context.Context) (string, error) {
		value, err := resolve(ctx)

		return keys.String(reflect.ValueOf(value)), err
	}
}

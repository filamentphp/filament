package filters

import (
	"context"
	"errors"
	"reflect"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
)

// SelectFilter limits equality comparisons to enabled option keys.
type SelectFilter struct {
	Filter
	options map[string]any
	load    func(context.Context) ([]forms.SelectOption, error)
}

var _ filament.ListFilter = (*SelectFilter)(nil)

// NewSelectFilter returns a filter with no permitted values yet.
func NewSelectFilter(name string) *SelectFilter {
	return &SelectFilter{Filter: *NewFilter(name)}
}

// Attribute changes which column this filter compares.
func (f *SelectFilter) Attribute(column string) *SelectFilter {
	f.attribute = column

	return f
}

// WithoutAttribute restores the attribute with the filter's name.
func (f *SelectFilter) WithoutAttribute() *SelectFilter {
	return f.Attribute(f.name)
}

// Options replaces the choices with value and label pairs, select options or
// a callback that runs only when the caller requests this filter.
func (f *SelectFilter) Options[V [][2]string | []forms.SelectOption | func(context.Context) ([]forms.SelectOption, error)](options V) *SelectFilter {
	switch value := any(options).(type) {
	case [][2]string:
		fixed := make([]forms.SelectOption, len(value))
		for index, pair := range value {
			fixed[index] = forms.NewSelectOption(pair[0], pair[1])
		}

		return f.Options(fixed)
	case []forms.SelectOption:
		fixed, err := optionKeys(value)
		if err != nil {
			panic(err)
		}
		f.options, f.load = fixed, nil
	case func(context.Context) ([]forms.SelectOption, error):
		if value == nil {
			panic("filament: Options takes a callback, not nil")
		}
		f.options, f.load = nil, value
	}

	return f
}

// ResolveValue returns the configured key, preserving its database type.
func (f *SelectFilter) ResolveValue(ctx context.Context, value any) (any, error) {
	key := reflect.ValueOf(value)
	if !keys.IsScalar(key.Kind()) {
		return nil, errors.New("filament: invalid filter")
	}
	allowed := f.options
	if f.load != nil {
		options, err := f.load(ctx)
		if err != nil {
			return nil, err
		}
		allowed, err = optionKeys(options)
		if err != nil {
			return nil, err
		}
	}
	option, ok := allowed[keys.String(key)]
	if !ok {
		return nil, errors.New("filament: invalid filter")
	}

	return option, nil
}

// Clone returns a copy for a named list to customize.
func (f *SelectFilter) Clone() filament.ListFilter { return new(*f) }

func optionKeys(options []forms.SelectOption) (map[string]any, error) {
	allowed := make(map[string]any, len(options))
	for _, option := range options {
		choices := option.Options
		if choices == nil {
			choices = []forms.SelectOption{option}
		}
		for _, choice := range choices {
			if choice.Options != nil {
				return nil, errors.New("filament: select option groups cannot contain groups")
			}
			if choice.Disabled {
				continue
			}
			key := choice.Key()
			if previous, exists := allowed[choice.Value]; exists && previous != key {
				return nil, errors.New("filament: ambiguous select filter value")
			}
			allowed[choice.Value] = key
		}
	}

	return allowed, nil
}

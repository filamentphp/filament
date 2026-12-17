package filters

import (
	"context"
	"errors"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
)

// SelectFilter limits equality comparisons to enabled option keys.
type SelectFilter struct {
	Filter
	choices []forms.SelectOption
	options map[string]optionKey
	load    func(context.Context) ([]forms.SelectOption, error)
}

type optionKey struct {
	value any
	order int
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
// a callback that runs when comparing, displaying or describing this filter.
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
		f.choices = slices.Clone(value)
		for index := range f.choices {
			f.choices[index].Options = slices.Clone(f.choices[index].Options)
		}
		f.options, f.load = fixed, nil
	case func(context.Context) ([]forms.SelectOption, error):
		if value == nil {
			panic("filament: Options takes a callback, not nil")
		}
		f.choices, f.options, f.load = nil, nil, value
	}

	return f
}

// ResolveValue returns the configured key, preserving its database type.
func (f *SelectFilter) ResolveValue(ctx context.Context, value any) (any, error) {
	key := reflect.ValueOf(value)
	if !keys.IsScalar(key.Kind()) {
		return nil, filament.InvalidSelection("filters." + f.name)
	}
	resolved, err := f.resolve(ctx)
	if err != nil {
		return nil, err
	}
	option, ok := resolved.options[keys.String(key)]
	if !ok {
		return nil, filament.InvalidSelection("filters." + f.name)
	}

	return option.value, nil
}

// ForTable uses the same choices for the comparison and its local select.
func (f *SelectFilter) ForTable(ctx context.Context) (context.Context, filament.Field, error) {
	resolved, err := f.resolve(ctx)
	if err != nil {
		return ctx, nil, err
	}
	if f.load != nil {
		ctx = context.WithValue(ctx, selectOptionsKey{f}, resolved)
	}

	return ctx, forms.NewSelect(f.name).Placeholder("All").Options(resolved.choices), nil
}

// Clone returns a copy for a list to customize.
func (f *SelectFilter) Clone() filament.ListFilter { return new(*f) }

func init() {
	fields.SelectFilterValues = func(ctx context.Context, filter any) ([]string, error) {
		selectFilter, ok := filter.(interface {
			resolve(context.Context) (*SelectFilter, error)
		})
		if !ok {
			return nil, nil
		}
		resolved, err := selectFilter.resolve(ctx)
		if err != nil {
			return nil, err
		}
		values := make([]string, len(resolved.options))
		for value, key := range resolved.options {
			values[key.order] = value
		}

		return values, nil
	}
}

type selectOptionsKey struct{ filter *SelectFilter }

func (f *SelectFilter) resolve(ctx context.Context) (*SelectFilter, error) {
	if f.load == nil {
		return f, nil
	}
	if resolved, ok := ctx.Value(selectOptionsKey{f}).(*SelectFilter); ok {
		return resolved, nil
	}
	choices, err := f.load(ctx)
	if err != nil {
		return nil, err
	}
	allowed, err := optionKeys(choices)
	if err != nil {
		return nil, err
	}

	return &SelectFilter{Filter: f.Filter, choices: choices, options: allowed}, nil
}

func optionKeys(options []forms.SelectOption) (map[string]optionKey, error) {
	allowed := make(map[string]optionKey, len(options))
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
			if previous, exists := allowed[choice.Value]; !exists {
				allowed[choice.Value] = optionKey{key, len(allowed)}
			} else if previous.value != key {
				return nil, errors.New("filament: ambiguous select filter value")
			}
		}
	}

	return allowed, nil
}

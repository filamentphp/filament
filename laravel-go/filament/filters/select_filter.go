package filters

import (
	"context"
	"errors"
	"reflect"
	"slices"
	"sync"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

// SelectFilter limits equality comparisons to enabled option keys.
type SelectFilter struct {
	TextFilter
	choices []forms.SelectOption
	options map[string]optionKey
	load    *func(context.Context) ([]forms.SelectOption, error)
}

type optionKey struct {
	value any
	order int
}

var _ filament.ListFilter = (*SelectFilter)(nil)

// NewSelectFilter returns a filter with no permitted values yet.
func NewSelectFilter(name string) *SelectFilter {
	return &SelectFilter{TextFilter: *NewTextFilter(name)}
}

// NewSelectFilterFromAttribute filters the case's attribute, keeps the case,
// and permits the options set by [filament.Attribute.Options] when they're a
// fixed list. Otherwise a model field can supply its own Options method.
// Options callbacks and expressions need a form, so they aren't copied.
func NewSelectFilterFromAttribute(attributeCase filament.HasAttribute) *SelectFilter {
	attribute := attributeCase.Attribute()
	filter := NewSelectFilter(attribute.Name())
	filter.attributeCase = attributeCase
	if options, ok := fields.AttributeOptions(attribute).([]forms.SelectOption); ok {
		filter.Options(options)
	} else {
		filter.Options(func(ctx context.Context) ([]forms.SelectOption, error) {
			if infer, ok := ctx.Value(fields.FilterOptions{}).(func(*filament.Attribute) []forms.SelectOption); ok {
				return infer(attribute), nil
			}

			return nil, nil
		})
	}

	return filter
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

// Default selects an option when a table first loads or is reset.
func (f *SelectFilter) Default[V filterDefault](state V) *SelectFilter {
	f.TextFilter.Default(state)

	return f
}

// WithoutDefault removes the table's initial selection.
func (f *SelectFilter) WithoutDefault() *SelectFilter {
	f.TextFilter.WithoutDefault()

	return f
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
		f.choices, f.options, f.load = nil, nil, &value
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

	return ctx, forms.NewSelect(f.name).Placeholder(localization.Get(ctx, "filament-tables::table.filters.select.placeholder")).Options(resolved.choices), nil
}

// Clone returns a copy for a list to customize.
func (f *SelectFilter) Clone() filament.ListFilter { return new(*f) }

func (f *SelectFilter) selectFilter() *SelectFilter { return f }

func init() {
	type selectable interface{ selectFilter() *SelectFilter }
	fields.ShareSelectFilterOptions = func(ctx context.Context, source, override any) context.Context {
		original, hasSource := source.(selectable)
		selected, hasOverride := override.(selectable)
		if !hasSource || !hasOverride {
			return ctx
		}
		// A cloned filter retains its loader unless Options replaced it.
		base, filter := original.selectFilter(), selected.selectFilter()
		if base.load == nil || base.load != filter.load {
			return ctx
		}
		load := sync.OnceValues(func() (*SelectFilter, error) { return base.resolve(ctx) })

		return context.WithValue(context.WithValue(ctx, selectOptionsKey{base}, load), selectOptionsKey{filter}, load)
	}
	fields.SelectFilterValues = func(ctx context.Context, filter any) (context.Context, []string, error) {
		selectFilter, ok := filter.(selectable)
		if !ok {
			return ctx, nil, nil
		}
		original := selectFilter.selectFilter()
		resolved, err := original.resolve(ctx)
		if err != nil {
			return ctx, nil, err
		}
		if original.load != nil {
			ctx = context.WithValue(ctx, selectOptionsKey{original}, resolved)
		}
		values := make([]string, len(resolved.options))
		for value, key := range resolved.options {
			values[key.order] = value
		}

		return ctx, values, nil
	}
}

type selectOptionsKey struct{ filter *SelectFilter }

func (f *SelectFilter) resolve(ctx context.Context) (*SelectFilter, error) {
	if f.load == nil {
		return f, nil
	}
	switch resolved := ctx.Value(selectOptionsKey{f}).(type) {
	case *SelectFilter:
		return resolved, nil
	case func() (*SelectFilter, error):
		return resolved()
	}
	choices, err := (*f.load)(ctx)
	if err != nil {
		return nil, err
	}
	allowed, err := optionKeys(choices)
	if err != nil {
		return nil, err
	}

	return &SelectFilter{TextFilter: f.TextFilter, choices: choices, options: allowed}, nil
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

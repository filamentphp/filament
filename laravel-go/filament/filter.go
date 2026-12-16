package filament

import (
	"reflect"
	"strconv"
)

// ListFilter is a [Filter] or [SelectFilter] on a [RecordList].
type ListFilter interface {
	Name() string
	column() string
	resolveValue(value any) (any, bool)
	clone() ListFilter
}

// Filter compares a readable attribute to a scalar value.
type Filter struct {
	name      string
	attribute string
}

// NewFilter filters the attribute with the same name by default.
func NewFilter(name string) *Filter {
	return &Filter{name: name, attribute: name}
}

// Name returns the key callers pass in [ListOptions.Filters].
func (f *Filter) Name() string { return f.name }

// Attribute changes which column this filter compares.
func (f *Filter) Attribute(column string) *Filter {
	f.attribute = column

	return f
}

// WithoutAttribute restores the attribute with the filter's name.
func (f *Filter) WithoutAttribute() *Filter {
	return f.Attribute(f.name)
}

func (f *Filter) column() string { return f.attribute }

func (f *Filter) resolveValue(value any) (any, bool) {
	kind := reflect.ValueOf(value).Kind()

	return value, integerOrString(kind) || kind == reflect.Bool || kind == reflect.Float32 || kind == reflect.Float64
}

func (f *Filter) clone() ListFilter { return new(*f) }

// SelectFilter limits equality comparisons to its option keys.
type SelectFilter struct {
	Filter
	options map[string]selectFilterOption
}

type selectFilterOption struct {
	key   any
	label string
}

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

// Options replaces the permitted keys and their labels.
func (f *SelectFilter) Options[K ~string | ~int | ~int8 | ~int16 | ~int32 | ~int64 | ~uint | ~uint8 | ~uint16 | ~uint32 | ~uint64](options map[K]string) *SelectFilter {
	f.options = make(map[string]selectFilterOption, len(options))
	for key, label := range options {
		f.options[selectFilterKey(reflect.ValueOf(key))] = selectFilterOption{key, label}
	}

	return f
}

func (f *SelectFilter) resolveValue(value any) (any, bool) {
	key := reflect.ValueOf(value)
	if !integerOrString(key.Kind()) {
		return nil, false
	}
	option, ok := f.options[selectFilterKey(key)]

	return option.key, ok
}

func (f *SelectFilter) clone() ListFilter { return new(*f) }

// A named key's String method may return a display label, not its database value.
func selectFilterKey(key reflect.Value) string {
	switch key.Kind() {
	case reflect.String:
		return key.String()
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return strconv.FormatInt(key.Int(), 10)
	default:
		return strconv.FormatUint(key.Uint(), 10)
	}
}
